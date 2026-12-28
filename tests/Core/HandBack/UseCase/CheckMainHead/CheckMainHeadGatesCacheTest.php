<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\HandBack\UseCase\CheckMainHead;

use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\HandBack\Contract\CheckVerdict;
use Intakt\Core\HandBack\Domain\FinishedGates;
use Intakt\Core\HandBack\Domain\GatesCacheKey;
use Intakt\Core\HandBack\Domain\GatesCacheOrigin;
use Intakt\Core\HandBack\Infrastructure\GatesCaches;
use Intakt\Core\HandBack\UseCase\CheckHandBack\RepositoryGit;
use Intakt\Core\HandBack\UseCase\CheckMainHead\CheckMainHead;
use Intakt\Core\HandBack\UseCase\RunCheckJob\CheckedHead;
use Intakt\Core\HandBack\UseCase\RunCheckJob\CheckGatesCache;
use Intakt\Core\HandBack\UseCase\RunCheckJob\CheckHeadInJob;
use Intakt\Core\HandBack\UseCase\RunCheckJob\GatesCacheRun;
use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Contract\JobCause;
use Intakt\Core\Job\Contract\JobEnd;
use Intakt\Core\Job\Contract\JobEventNotRecorded;
use Intakt\Core\Job\Contract\JobKeptFolder;
use Intakt\Core\Job\Contract\JobResult;
use Intakt\Core\Job\Contract\JobRunner;
use Intakt\Core\Job\Contract\JobSpec;
use Intakt\Plugin\Gate\Contract\GatesCacheStep;
use Intakt\Plugin\PhpGate\Infrastructure\PhpGate;
use Intakt\Tests\Core\HandBack\BuildHistory;
use Intakt\Tests\Core\HandBack\CheckJobsFor;
use Intakt\Tests\Core\HandBack\FailingLockStore;
use Intakt\Tests\Core\HandBack\UnreleasableLockStore;
use Intakt\Tests\Core\Job\OutputFiles;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Process\Process;
use Throwable;

#[CoversClass(CheckGatesCache::class)]
#[CoversClass(GatesCacheRun::class)]
#[CoversClass(CheckHeadInJob::class)]
#[UsesClass(CheckMainHead::class)]
#[UsesClass(CheckedHead::class)]
#[UsesClass(FinishedGates::class)]
#[UsesClass(GatesCacheKey::class)]
#[UsesClass(GatesCacheOrigin::class)]
#[UsesClass(GatesCaches::class)]
#[UsesClass(GatesCacheStep::class)]
#[UsesClass(PhpGate::class)]
final class CheckMainHeadGatesCacheTest extends TestCase
{
    private const string INSTALLED = "\$ composer install\n";

    private const string EVERY_GATE_ENDED = "{\"gate\":\"cs\",\"ok\":true}\n{\"gate\":\"rector\",\"ok\":true}\n{\"gate\":\"phpstan\",\"ok\":true}\n";

    private BuildHistory $history;

    private BufferingLogger $logger;

    /** @var list<JobSpec> */
    private array $ran = [];

    /**
     * @return iterable<string, array{JobResult, CheckVerdict}>
     */
    public static function checksWhoseGatesEnded(): iterable
    {
        yield 'passed' => [self::endedWith(JobCause::Exited, self::EVERY_GATE_ENDED."{\"result\":\"pass\",\"failed\":[]}\n", ['check-result' => "passed\n"]), CheckVerdict::Passed];
        yield 'failed in phpstan' => [self::endedWith(JobCause::Exited, "{\"gate\":\"cs\",\"ok\":true}\n{\"gate\":\"rector\",\"ok\":true}\n{\"gate\":\"phpstan\",\"ok\":false}\n{\"result\":\"fail\",\"failed\":[\"phpstan\"]}\n", ['check-result' => "failed 1\n"]), CheckVerdict::Failed];
        yield 'timed out after its last gate line' => [self::endedWith(JobCause::TimedOut, self::EVERY_GATE_ENDED), CheckVerdict::TimedOut];
        yield 'killed for memory after its last gate line' => [self::endedWith(JobCause::MemoryKilled, self::EVERY_GATE_ENDED), CheckVerdict::MemoryKilled];
    }

    #[DataProvider('checksWhoseGatesEnded')]
    public function testACheckOfMainWhoseGatesEndedSavesItsCacheWhateverItsVerdict(JobResult $left, CheckVerdict $verdict): void
    {
        $main = $this->givenMainLocks();

        $seen = $this->whenMainIsChecked($this->runnerLeaving($left));

        self::assertSame($verdict, $seen);
        $entry = $this->onlyEntry();
        self::assertStringEqualsFile($entry.'/cache/phpstan-0a1b/resultCache.php', "<?php return [];\n");
        self::assertJsonStringEqualsJsonFile($entry.'/entry.json', (string) json_encode(['commit' => $main, 'saved_at' => '2026-11-20T10:00:00.000000Z']));
    }

    /**
     * @return iterable<string, array{JobResult}>
     */
    public static function checksStoppedBeforeTheGatesEnded(): iterable
    {
        yield 'timed out during phpstan' => [self::endedWith(JobCause::TimedOut, "{\"gate\":\"cs\",\"ok\":true}\n{\"gate\":\"rector\",\"ok\":true}\n")];
        yield 'timed out while a gate line was written' => [self::endedWith(JobCause::TimedOut, "{\"gate\":\"cs\",\"ok\":true}\n{\"gate\":\"rector\",\"ok\":true}\n{\"gate\":\"phpstan\",\"o")];
        yield 'killed for memory before any gate ended' => [self::endedWith(JobCause::MemoryKilled, '')];
        yield 'missing tools' => [self::endedWith(JobCause::Exited, "{\"error\":\"missing tools\",\"missing\":[\"gitleaks\"]}\n", ['check-result' => "failed 2\n"])];
    }

    #[DataProvider('checksStoppedBeforeTheGatesEnded')]
    public function testACheckOfMainStoppedBeforeEveryGateEndedSavesNothing(JobResult $left): void
    {
        $this->givenMainLocks();

        $this->whenMainIsChecked($this->runnerLeaving($left));

        self::assertSame([], $this->entries());
        self::assertDirectoryDoesNotExist($this->ranCheck()->kept->hostPath ?? '');
    }

    // Without the script's mark, because the gates then ran without the folder and what it holds can be half a copy.
    public function testACheckWhoseGatesRanWithoutTheFolderSavesNothing(): void
    {
        $this->givenMainLocks();
        $left = new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of([
            'check.log' => self::INSTALLED.self::EVERY_GATE_ENDED,
            'check-step' => strlen(self::INSTALLED)."\n",
            'check-result' => "passed\n",
        ]));

        $this->whenMainIsChecked($this->runnerLeaving($left));

        self::assertSame([], $this->entries());
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function foldersWithoutAnAnalyserResult(): iterable
    {
        yield 'nothing' => [[]];
        yield 'only the test times' => [['tests/durations.json']];
        yield 'only what the analysers keep beside their results' => [['rector-paths/0a1b.json', 'phpstan-0a1b/resultCache-analysisTimes.dat', 'phpstan-0a1b/cache/PHPStan/0a/1b.php']];
    }

    /**
     * @param list<string> $files
     */
    #[DataProvider('foldersWithoutAnAnalyserResult')]
    public function testAFolderWithoutAnAnalyserResultIsNeverSaved(array $files): void
    {
        $this->givenMainLocks();

        $this->whenMainIsChecked($this->passingRunner(static function (string $folder) use ($files): void {
            foreach ($files as $file) {
                new Filesystem()->dumpFile($folder.'/'.$file, "no result\n");
            }
        }));

        self::assertSame([], $this->entries());
        self::assertSame([], $this->warnings());
    }

    public function testARunFolderThatIsGoneAfterTheJobLeavesTheVerdictAndIsLogged(): void
    {
        $this->givenMainLocks();

        $verdict = $this->whenMainIsChecked($this->passingRunner(static function (string $folder): void {
            new Filesystem()->remove($folder);
        }));

        self::assertSame(CheckVerdict::Passed, $verdict);
        self::assertSame(['Saving the gates cache of a check of main failed.'], $this->warnings());
        self::assertSame([], $this->entries());
    }

    public function testTheJobGetsAFolderOfItsOwnAndNeverTheStore(): void
    {
        $main = $this->givenMainLocks();

        $this->whenMainIsChecked($this->passingRunner());

        $check = $this->ranCheck();
        self::assertSame($this->history->folder.'/gates-cache-runs/'.$main, $check->kept?->hostPath);
        self::assertSame(
            ['--main', $main, '--gates-cache', 'INTAKT_GATES_CACHE', 'bin/check --only=cs,phpstan,rector', '--', 'composer install --no-interaction --no-progress', 'bin/check --only=cs,phpstan,rector'],
            array_slice([...$check->command], 5),
        );
        foreach ($check->inputs as $input) {
            self::assertStringNotContainsString('/gates-cache', $input->hostPath);
        }
        self::assertDirectoryDoesNotExist($check->kept->hostPath);
    }

    public function testACheckOfMainStartsFromTheEntryOfItsOwnKeyAndSavesItsResultsAsANewOne(): void
    {
        $main = $this->givenMainLocks();
        $this->givenAnEntrySavedUnder($this->keyOfMain(), 'one hour ago');

        $this->whenMainIsChecked($this->passingRunner());

        $command = [...$this->ranCheck()->command];
        self::assertSame(['--warm-from', '/input/gates-cache', 'one hour ago', '60'], array_slice($command, (int) array_search('--warm-from', $command, true), 4));
        self::assertCount(2, $this->entries());
        self::assertStringContainsString($main, new Filesystem()->readFile($this->entries()[1].'/entry.json'));
    }

    public function testACheckOfMainStartsFromNoEntryOfAnotherKeyBecauseItWouldSaveItsResultsUnderItsOwn(): void
    {
        $this->givenMainLocks();
        $this->givenAnEntrySavedUnder(GatesCacheKey::of('other gates', '8.5.12'), 'one hour ago');

        $this->whenMainIsChecked($this->passingRunner());

        self::assertNotContains('--warm-from', [...$this->ranCheck()->command]);
        self::assertCount(2, $this->entries());
    }

    public function testACheckWithADependencySnapshotTakesItsPlatformAndProbesOnce(): void
    {
        $this->givenMainLocks();
        $this->history->commitFile('composer.json', "{}\n", 'Add the manifest');
        $this->history->push('main');

        $this->whenMainIsChecked($this->passingRunner());

        self::assertSame(['probe', 'install', 'check'], array_map(static fn (JobSpec $spec): string => explode('-', $spec->id->value)[0], $this->ran));
        $command = [...$this->ranCheck()->command];
        self::assertSame(['--gates-cache', '--dependencies'], array_values(array_intersect($command, ['--gates-cache', '--dependencies'])));
        self::assertCount(1, $this->entries());
    }

    public function testACheckWithAConfiguredCommandGetsNoGatesCache(): void
    {
        $this->givenMainLocks();

        $this->whenMainIsChecked($this->passingRunner(), 'make check');

        self::assertNull($this->ranCheck()->kept);
        self::assertNotContains('--gates-cache', [...$this->ranCheck()->command]);
        self::assertSame([], $this->entries());
    }

    public function testAMainWithoutALockFileGetsNoGatesCache(): void
    {
        $this->history->checkout('main');
        $this->history->commitFile('config/gates/composer.lock', "{}\n", 'Add a file that is only named like the lock file');
        $this->history->push('main');

        $this->whenMainIsChecked($this->passingRunner());

        self::assertNull($this->ranCheck()->kept);
        self::assertSame([], $this->entries());
        self::assertSame([], $this->warnings());
    }

    public function testAPlatformTheProbeCannotTellLeavesTheCheckWithoutAGatesCache(): void
    {
        $this->givenMainLocks();
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(function (JobSpec $spec): JobResult {
            $this->ran[] = $spec;

            return new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of(['check-result' => "passed\n"]));
        });

        self::assertSame(CheckVerdict::Passed, $this->whenMainIsChecked($runner));
        self::assertNull($this->ranCheck()->kept);
        self::assertSame(['A check runs without a gates cache.'], $this->warnings());
    }

    public function testAMainWhoseGatesGitCannotListLeavesTheCheckWithoutAGatesCacheAndIsLogged(): void
    {
        $this->givenMainLocks();
        $this->history->commitFile('config/gates/rules.php', "<?php\n", 'Add a gate');
        $this->history->push('main');
        $gates = trim(new Process(['git', 'rev-parse', 'HEAD:config/gates'], $this->history->work)->mustRun()->getOutput());
        $lost = $this->history->mirror.'/objects/'.substr($gates, 0, 2).'/'.substr($gates, 2);
        self::assertFileExists($lost);
        new Filesystem()->remove($lost);

        self::assertSame(CheckVerdict::Passed, $this->whenMainIsChecked($this->passingRunner()));
        self::assertNull($this->ranCheck()->kept);
        self::assertSame(['A check runs without a gates cache.'], $this->warnings());
    }

    /**
     * @return iterable<string, array{Throwable}>
     */
    public static function failuresOfTheProbe(): iterable
    {
        yield 'the engine fails' => [DockerEngineFailed::noSocket('/var/run/docker.sock')];
        yield 'the event is not recorded' => [JobEventNotRecorded::for('job.started', 'the disk is full')];
    }

    #[DataProvider('failuresOfTheProbe')]
    public function testAProbeThatThrowsLeavesTheCheckWithoutAGatesCacheAndIsLogged(Throwable $failure): void
    {
        $this->givenMainLocks();
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(function (JobSpec $spec) use ($failure): JobResult {
            $this->ran[] = $spec;

            return str_starts_with($spec->id->value, 'probe-') ? throw $failure : new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of(['check-result' => "passed\n"]));
        });

        self::assertSame(CheckVerdict::Passed, $this->whenMainIsChecked($runner));
        self::assertNull($this->ranCheck()->kept);
        self::assertSame(['A check runs without a gates cache.'], $this->warnings());
    }

    public function testTheKeyFollowsTheFilesOfTheGates(): void
    {
        $this->givenMainLocks();
        $this->whenMainIsChecked($this->passingRunner());
        $before = $this->keysOfTheEntries();
        $this->history->commitFile('config/gates/src/Fixer.php', "<?php\n", 'Change a gate');
        $this->history->push('main');

        $this->whenMainIsChecked($this->passingRunner());

        self::assertCount(1, $before);
        self::assertCount(2, array_unique($this->keysOfTheEntries()));
    }

    public function testACacheThatCannotBeSavedLeavesTheVerdictAndIsLogged(): void
    {
        $this->givenMainLocks();
        new Filesystem()->dumpFile($this->history->folder.'/gates-caches', "a file where the store goes\n");

        self::assertSame(CheckVerdict::Passed, $this->whenMainIsChecked($this->passingRunner()));
        self::assertSame(['Saving the gates cache of a check of main failed.'], $this->warnings());
        self::assertDirectoryDoesNotExist($this->ranCheck()->kept->hostPath ?? '');
    }

    public function testAFolderTheJobLeftUnreadableLeavesTheVerdictAndIsLogged(): void
    {
        if (0 === posix_geteuid()) {
            self::markTestSkipped('Root reads a folder whatever its mode.');
        }

        $this->givenMainLocks();

        $verdict = $this->whenMainIsChecked($this->passingRunner(static function (string $folder): void {
            mkdir($folder.'/closed', 0o000);
        }));

        self::assertSame(CheckVerdict::Passed, $verdict);
        self::assertSame(['Saving the gates cache of a check of main failed.', 'The gates cache folder of a check could not be removed.'], $this->warnings());
        self::assertSame([], $this->entries());
    }

    public function testAnUnreadableLeftoverOfACrashedRunLeavesTheCheckWithoutAGatesCache(): void
    {
        if (0 === posix_geteuid()) {
            self::markTestSkipped('Root reads a folder whatever its mode.');
        }

        $main = $this->givenMainLocks();
        $leftover = $this->history->folder.'/gates-cache-runs/'.$main;
        new Filesystem()->mkdir($leftover);
        mkdir($leftover.'/closed', 0o000);

        self::assertSame(CheckVerdict::Passed, $this->whenMainIsChecked($this->passingRunner()));
        self::assertNull($this->ranCheck()->kept);
        self::assertSame(['A check runs without a gates cache.'], $this->warnings());
        self::assertTrue(new CheckJobsFor($this->history->folder)->locks()->createLock('intakt-gates-cache-run-'.$main, ttl: null)->acquire());
    }

    public function testARunFolderThatCannotBeMadeLeavesTheCheckWithoutAGatesCache(): void
    {
        $this->givenMainLocks();
        new Filesystem()->dumpFile($this->history->folder.'/gates-cache-runs', "a file where the run folders go\n");

        self::assertSame(CheckVerdict::Passed, $this->whenMainIsChecked($this->passingRunner()));
        self::assertNull($this->ranCheck()->kept);
        self::assertSame(['A check runs without a gates cache.'], $this->warnings());
    }

    public function testARunFolderTheEngineCannotSeeLeavesMainsVerdictAndSavesNothing(): void
    {
        $this->givenMainLocks();

        $verdict = $this->whenMainIsChecked($this->passingRunner(static function (string $folder): never {
            throw DockerEngineFailed::refused('containers/create', 400, 'invalid mount config for type "bind": bind source path does not exist: '.$folder);
        }));

        self::assertSame(CheckVerdict::Passed, $verdict);
        self::assertNull($this->ranCheck()->kept);
        self::assertSame('bin/check --only=cs,phpstan,rector', array_last([...$this->ranCheck()->command]));
        self::assertSame([], $this->entries());
        self::assertSame(['The container engine refused a check. Its gates cache may be the cause, so the check runs again without one.'], $this->warnings());
    }

    public function testALockStoreThatIsDownLeavesTheCheckWithoutAGatesCache(): void
    {
        $this->givenMainLocks();

        self::assertSame(CheckVerdict::Passed, $this->verdictWithRunLocksOn(new FailingLockStore()));
        self::assertNull($this->ranCheck()->kept);
        self::assertSame(['A check runs without a gates cache.'], $this->warnings());
    }

    public function testALockThatCannotBeReleasedLeavesTheVerdictAndTheSavedCache(): void
    {
        $this->givenMainLocks();

        self::assertSame(CheckVerdict::Passed, $this->verdictWithRunLocksOn(new UnreleasableLockStore()));
        self::assertCount(1, $this->entries());
        self::assertSame(['The gates cache lock of a check could not be released.'], $this->warnings());
    }

    public function testASecondCheckOfTheSameCommitLeavesTheRunningOnesFolderAlone(): void
    {
        $main = $this->givenMainLocks();
        $running = $this->history->folder.'/gates-cache-runs/'.$main;
        new Filesystem()->dumpFile($running.'/rector/cache', "half written\n");
        $lock = new CheckJobsFor($this->history->folder)->locks()->createLock('intakt-gates-cache-run-'.$main, ttl: null);
        self::assertTrue($lock->acquire());

        self::assertSame(CheckVerdict::Passed, $this->whenMainIsChecked($this->passingRunner()));

        self::assertNull($this->ranCheck()->kept);
        self::assertStringEqualsFile($running.'/rector/cache', "half written\n");
        $lock->release();
    }

    public function testACheckOfAnotherCommitRemovesTheFolderAKilledCheckLeft(): void
    {
        $this->givenMainLocks();
        $abandoned = $this->givenARunFolderOf(str_repeat('a', 40));

        self::assertSame(CheckVerdict::Passed, $this->whenMainIsChecked($this->passingRunner()));

        self::assertDirectoryDoesNotExist($abandoned);
        self::assertSame([], $this->warnings());
    }

    public function testACheckRemovesAKilledChecksFolderAndLeavesARunningOnesAlone(): void
    {
        $this->givenMainLocks();
        $abandoned = $this->givenARunFolderOf(str_repeat('a', 40));
        $running = $this->givenARunFolderOf(str_repeat('b', 40));
        $lock = $this->givenARunningCheckOf(str_repeat('b', 40));

        $this->whenMainIsChecked($this->passingRunner());

        self::assertDirectoryDoesNotExist($abandoned);
        self::assertStringEqualsFile($running.'/rector/cache', "half written\n");
        self::assertSame([], $this->warnings());
        $lock->release();
    }

    public function testAFolderLeftAloneWhileItsCheckRanGoesWithTheFirstCheckAfterItWasKilled(): void
    {
        $this->givenMainLocks();
        $folder = $this->givenARunFolderOf(str_repeat('b', 40));
        $lock = $this->givenARunningCheckOf(str_repeat('b', 40));
        $this->whenMainIsChecked($this->passingRunner());
        self::assertDirectoryExists($folder);

        // As the kernel does when the worker dies, because a file lock ends with its process and the folder does not.
        $lock->release();
        $this->whenMainIsChecked($this->passingRunner());

        self::assertDirectoryDoesNotExist($folder);
    }

    public function testACheckThatGetsNoGatesCacheRemovesTheFolderOfAKilledCheckToo(): void
    {
        $this->givenMainLocks();
        $abandoned = $this->givenARunFolderOf(str_repeat('a', 40));

        $this->whenMainIsChecked($this->passingRunner(), 'make check');

        self::assertNull($this->ranCheck()->kept);
        self::assertDirectoryDoesNotExist($abandoned);
    }

    public function testOnlyFoldersNamedAfterAWholeCommitAreRemoved(): void
    {
        $this->givenMainLocks();
        $abandoned = $this->givenARunFolderOf(str_repeat('a', 64));
        $others = array_map($this->givenARunFolderOf(...), ['lost+found', str_repeat('a', 39), str_repeat('a', 41), str_repeat('A', 40)]);

        $this->whenMainIsChecked($this->passingRunner());

        self::assertDirectoryDoesNotExist($abandoned);
        foreach ($others as $other) {
            self::assertDirectoryExists($other);
        }
    }

    public function testAKilledChecksFolderThatCannotBeRemovedIsLoggedAndCostsNeitherTheOthersNorTheCheckItsCache(): void
    {
        if (0 === posix_geteuid()) {
            self::markTestSkipped('Root reads a folder whatever its mode.');
        }

        $this->givenMainLocks();
        $removable = [$this->givenARunFolderOf(str_repeat('a', 40)), $this->givenARunFolderOf(str_repeat('c', 40))];
        mkdir($this->givenARunFolderOf(str_repeat('b', 40)).'/closed', 0o000);

        self::assertSame(CheckVerdict::Passed, $this->whenMainIsChecked($this->passingRunner()));

        self::assertSame(['A check could not remove the gates cache folder of another commit.'], $this->warnings());
        self::assertCount(1, $this->entries());
        self::assertDirectoryDoesNotExist($removable[0]);
        self::assertDirectoryDoesNotExist($removable[1]);
        self::assertTrue(new CheckJobsFor($this->history->folder)->locks()->createLock('intakt-gates-cache-run-'.str_repeat('b', 40), ttl: null)->acquire());
    }

    public function testALockStoreThatIsDownKeepsTheFolderOfAnotherCommitAndIsLogged(): void
    {
        $this->givenMainLocks();
        $folder = $this->givenARunFolderOf(str_repeat('a', 40));

        self::assertSame(CheckVerdict::Passed, $this->verdictWithRunLocksOn(new FailingLockStore()));

        self::assertDirectoryExists($folder);
        self::assertSame(['A check could not remove the gates cache folder of another commit.', 'A check runs without a gates cache.'], $this->warnings());
    }

    public function testRunFoldersThatCannotBeListedLeaveTheVerdictAndAreLogged(): void
    {
        if (0 === posix_geteuid()) {
            self::markTestSkipped('Root reads a folder whatever its mode.');
        }

        $this->givenMainLocks();
        $this->givenARunFolderOf(str_repeat('a', 40));
        new Filesystem()->chmod($this->history->folder.'/gates-cache-runs', 0o000);

        self::assertSame(CheckVerdict::Passed, $this->whenMainIsChecked($this->passingRunner()));
        self::assertContains('The gates cache folders of earlier checks could not be listed.', $this->warnings());
    }

    public function testTheRunFolderIsGoneAndTheCommitUnlockedWhenTheRunnerThrows(): void
    {
        $main = $this->givenMainLocks();
        $runner = $this->passingRunner(static function (): never {
            throw DockerEngineFailed::noSocket('/var/run/docker.sock');
        });

        try {
            $this->whenMainIsChecked($runner);
            self::fail('The runner did not throw.');
        } catch (DockerEngineFailed) {
        }

        self::assertDirectoryDoesNotExist($this->history->folder.'/gates-cache-runs/'.$main);
        self::assertTrue(new CheckJobsFor($this->history->folder)->locks()->createLock('intakt-gates-cache-run-'.$main, ttl: null)->acquire());
        self::assertSame([], $this->entries());
    }

    // The real script in the place of the container, so what it writes and what the orchestrator reads are proven to fit.
    public function testACheckScriptWhoseGateFailsLeavesACacheTheStoreKeeps(): void
    {
        $this->givenMainLocks();
        $this->history->commitFile('bin/check', <<<'SH'
            #!/bin/sh
            if [ "$*" != --only=cs,phpstan,rector ]; then echo "started with $*"; exit 2; fi
            echo results > "$INTAKT_GATES_CACHE/php-cs-fixer-0a1b.cache"
            echo '{"gate":"cs","ok":true}'
            echo '{"gate":"rector","ok":false}'
            echo '{"gate":"phpstan","ok":true}'
            echo '{"result":"fail","failed":["rector"]}'
            exit 1
            SH."\n", 'Add the check');
        new Filesystem()->chmod($this->history->work.'/bin/check', 0o755);
        new Process(['git', 'update-index', '--chmod=+x', 'bin/check'], $this->history->work)->mustRun();
        $this->history->commit('Make the check executable');
        $this->history->push('main');

        self::assertSame(CheckVerdict::Failed, $this->whenMainIsChecked($this->runnerOfTheRealScript()));

        self::assertStringEqualsFile($this->onlyEntry().'/cache/php-cs-fixer-0a1b.cache', "results\n");
    }

    protected function setUp(): void
    {
        $this->history = new BuildHistory();
        $this->logger = new BufferingLogger();
    }

    protected function tearDown(): void
    {
        $this->logger->cleanLogs();
        new Process(['chmod', '-R', 'u+rwX', $this->history->folder])->run();
        $this->history->remove();
    }

    /**
     * @param array<string, string> $files
     */
    private static function endedWith(JobCause $cause, string $gateOutput, array $files = []): JobResult
    {
        return new JobResult(new JobEnd($cause, 0), OutputFiles::of([
            'check.log' => self::INSTALLED.$gateOutput,
            'check-step' => strlen(self::INSTALLED)."\n",
            'gates-cache-used' => '',
            ...$files,
        ]));
    }

    private function givenMainLocks(): string
    {
        $this->history->checkout('main');
        $main = $this->history->commitFile('composer.lock', "{\"packages\": [], \"packages-dev\": []}\n", 'Lock the packages');
        $this->history->push('main');

        return $main;
    }

    private function givenARunFolderOf(string $commit): string
    {
        $folder = $this->history->folder.'/gates-cache-runs/'.$commit;
        new Filesystem()->dumpFile($folder.'/rector/cache', "half written\n");

        return $folder;
    }

    private function givenARunningCheckOf(string $commit): LockInterface
    {
        $lock = new CheckJobsFor($this->history->folder)->locks()->createLock('intakt-gates-cache-run-'.$commit, ttl: null);
        self::assertTrue($lock->acquire());

        return $lock;
    }

    /**
     * @param ?callable(string): void $fillsTheFolder
     */
    private function runnerLeaving(JobResult $left, ?callable $fillsTheFolder = null): JobRunner
    {
        $fillsTheFolder ??= static function (string $folder): void {
            new Filesystem()->dumpFile($folder.'/phpstan-0a1b/resultCache.php', "<?php return [];\n");
        };
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(function (JobSpec $spec) use ($left, $fillsTheFolder): JobResult {
            $this->ran[] = $spec;

            if (!str_starts_with($spec->id->value, 'check-')) {
                return $this->probedOrInstalled($spec);
            }

            if ($spec->kept instanceof JobKeptFolder) {
                $fillsTheFolder($spec->kept->hostPath);
            }

            return $left;
        });

        return $runner;
    }

    private function probedOrInstalled(JobSpec $spec): JobResult
    {
        if ($spec->kept instanceof JobKeptFolder) {
            new Filesystem()->dumpFile($spec->kept->hostPath.'/vendor/composer/installed.json', "{}\n");
        }

        return new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of(['platform' => '8.5.12', 'install-result' => "installed\n"]));
    }

    private function whenMainIsChecked(JobRunner $runner, ?string $configuredCommand = null): CheckVerdict
    {
        $jobs = new CheckJobsFor($this->history->folder, logger: $this->logger);

        return new CheckMainHead(new RepositoryGit(new HardenedGit()), $jobs->headInJob($runner))->run($this->history->mirror, 'job-image', $configuredCommand)->verdict;
    }

    private function onlyEntry(): string
    {
        $entries = $this->entries();
        self::assertCount(1, $entries);

        return $entries[0];
    }

    /**
     * @return list<string>
     */
    private function entries(): array
    {
        $entries = glob($this->history->folder.'/gates-caches/*/*');

        return false === $entries ? [] : $entries;
    }

    private function ranCheck(): JobSpec
    {
        $check = array_last($this->ran);
        self::assertInstanceOf(JobSpec::class, $check);
        self::assertStringStartsWith('check-', $check->id->value);

        return $check;
    }

    /**
     * @param ?callable(string): void $fillsTheFolder
     */
    private function passingRunner(?callable $fillsTheFolder = null): JobRunner
    {
        return $this->runnerLeaving(self::endedWith(JobCause::Exited, self::EVERY_GATE_ENDED, ['check-result' => "passed\n"]), $fillsTheFolder);
    }

    private function keyOfMain(): GatesCacheKey
    {
        return GatesCacheKey::of($this->history->inMirror('ls-tree', '-r', '-z', '--full-tree', 'main', '--', 'composer.lock', 'config/gates'), '8.5.12');
    }

    private function givenAnEntrySavedUnder(GatesCacheKey $key, string $commit): void
    {
        $saved = $this->history->folder.'/saved';
        new Filesystem()->dumpFile($saved.'/cs.cache', "saved before\n");
        new CheckJobsFor($this->history->folder)->gatesCaches('2026-11-20 09:00:00 UTC')->save($saved, new GatesCacheOrigin((string) realpath($this->history->mirror), $commit, $key));
    }

    /**
     * @return list<string>
     */
    private function keysOfTheEntries(): array
    {
        return array_map(static fn (string $entry): string => substr($entry, -64), $this->entries());
    }

    /**
     * @return list<string>
     */
    private function warnings(): array
    {
        $messages = [];

        foreach ($this->logger->cleanLogs() as $log) {
            self::assertIsArray($log);
            self::assertSame('warning', $log[0]);
            self::assertIsString($log[1]);
            $messages[] = $log[1];
        }

        return $messages;
    }

    private function verdictWithRunLocksOn(PersistingStoreInterface $store): CheckVerdict
    {
        $jobs = new CheckJobsFor(
            $this->history->folder,
            logger: $this->logger,
            gatesCacheRunLocks: new LockFactory($store),
        );

        return new CheckMainHead(new RepositoryGit(new HardenedGit()), $jobs->headInJob($this->passingRunner()))->run($this->history->mirror, 'job-image', null)->verdict;
    }

    private function runnerOfTheRealScript(): JobRunner
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(function (JobSpec $spec): JobResult {
            if (!str_starts_with($spec->id->value, 'check-')) {
                return $this->probedOrInstalled($spec);
            }

            $output = $this->history->folder.'/output';
            // A composer that installs nothing, because the job's own would reach the network.
            new Filesystem()->dumpFile($this->history->folder.'/shim/composer', "#!/bin/sh\n");
            new Filesystem()->chmod($this->history->folder.'/shim/composer', 0o755);
            new Filesystem()->mkdir([$output, $this->history->folder.'/job']);
            $command = array_map(fn (string $argument): string => '/input/mirror' === $argument ? $this->history->mirror : $argument, [...$spec->command]);
            $run = new Process($command, null, [
                'PATH' => $this->history->folder.'/shim:'.getenv('PATH'),
                'HOME' => $this->history->folder.'/job',
                'TMPDIR' => $this->history->folder.'/job',
                'INTAKT_JOB_OUTPUT' => $output,
                'INTAKT_JOB_KEPT' => $spec->kept->hostPath ?? '',
            ]);
            $run->run();
            $files = [];

            foreach (['check.log', 'check-step', 'check-result', 'gates-cache-used'] as $name) {
                $files[$name] = new Filesystem()->readFile($output.'/'.$name);
            }

            return new JobResult(new JobEnd(JobCause::Exited, (int) $run->getExitCode()), OutputFiles::of($files));
        });

        return $runner;
    }
}
