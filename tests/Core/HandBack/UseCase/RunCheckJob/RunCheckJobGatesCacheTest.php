<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\HandBack\UseCase\RunCheckJob;

use Closure;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\HandBack\Contract\CheckJob;
use Intakt\Core\HandBack\Contract\CheckJobOutcome;
use Intakt\Core\HandBack\Contract\CheckVerdict;
use Intakt\Core\HandBack\Contract\HandBack;
use Intakt\Core\HandBack\Domain\GatesCacheKey;
use Intakt\Core\HandBack\Domain\GatesCacheOrigin;
use Intakt\Core\HandBack\Infrastructure\GatesCacheLease;
use Intakt\Core\HandBack\Infrastructure\GatesCaches;
use Intakt\Core\HandBack\UseCase\RunCheckJob\CheckGatesCache;
use Intakt\Core\HandBack\UseCase\RunCheckJob\CheckHeadInJob;
use Intakt\Core\HandBack\UseCase\RunCheckJob\GatesCacheRun;
use Intakt\Core\HandBack\UseCase\RunCheckJob\RunCheckJob;
use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Contract\JobCause;
use Intakt\Core\Job\Contract\JobEnd;
use Intakt\Core\Job\Contract\JobInput;
use Intakt\Core\Job\Contract\JobKeptFolder;
use Intakt\Core\Job\Contract\JobResult;
use Intakt\Core\Job\Contract\JobRunner;
use Intakt\Core\Job\Contract\JobSpec;
use Intakt\Plugin\Forge\Contract\JobCredentials;
use Intakt\Tests\Core\HandBack\BuildHistory;
use Intakt\Tests\Core\HandBack\CheckJobsFor;
use Intakt\Tests\Core\Job\OutputFiles;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

#[CoversClass(CheckGatesCache::class)]
#[CoversClass(GatesCacheRun::class)]
#[CoversClass(CheckHeadInJob::class)]
#[UsesClass(RunCheckJob::class)]
#[UsesClass(GatesCaches::class)]
#[UsesClass(GatesCacheLease::class)]
#[UsesClass(GatesCacheKey::class)]
#[UsesClass(GatesCacheOrigin::class)]
final class RunCheckJobGatesCacheTest extends TestCase
{
    private const string PLATFORM = '8.5.12';

    private const string INSTALLED = "\$ composer install\n";

    private const string EVERY_GATE_ENDED = "{\"gate\":\"cs\",\"ok\":true}\n{\"gate\":\"rector\",\"ok\":true}\n{\"gate\":\"phpstan\",\"ok\":true}\n{\"gate\":\"tests\",\"ok\":true}\n{\"result\":\"pass\",\"failed\":[]}\n";

    private BuildHistory $history;

    private BufferingLogger $logger;

    /** @var list<JobSpec> */
    private array $ran = [];

    public function testAPullRequestHeadsCheckMountsMainsEntryReadOnlyAndNeverSavesItsOwnCache(): void
    {
        $this->givenMainLocks();
        $this->givenMainSaved('main', '08:45:00');
        $this->history->commitFile('feature.txt', "new\n", 'Add a feature');
        $before = $this->entries();

        $verdict = $this->whenTheHeadIsChecked($this->passingRunner());

        self::assertSame(CheckVerdict::Passed, $verdict);
        $check = $this->ranCheck();
        self::assertEquals(new JobInput($before[0].'/cache', '/input/gates-cache'), array_last($check->inputs));
        self::assertSame(['/input/gates-cache', 'main', '75'], $this->warmFrom());
        self::assertSame(['composer install --no-interaction --no-progress', 'bin/check --fast --skip=tests'], array_slice([...$check->command], -2));
        self::assertInstanceOf(JobKeptFolder::class, $check->kept);
        self::assertStringNotContainsString('/gates-caches', $check->kept->hostPath);
        self::assertDirectoryDoesNotExist($check->kept->hostPath);
        self::assertSame($before, $this->entries());
        self::assertStringEqualsFile($before[0].'/cache/cs.cache', "saved by main\n");
        self::assertSame([], $this->warnings());
    }

    public function testAPullRequestHeadWithChangedGatesStartsFromMainsNewestEntry(): void
    {
        $this->givenMainLocks();
        $this->givenMainSaved('older', '08:00:00');
        $this->givenMainSaved('newest', '09:00:00', GatesCacheKey::of('gates main had once', self::PLATFORM));
        $this->history->commitFile('config/gates/src/Fixer.php', "<?php\n", 'Change a gate');

        $this->whenTheHeadIsChecked($this->passingRunner());

        self::assertSame(['/input/gates-cache', 'newest', '60'], $this->warmFrom());
        self::assertCount(2, $this->entries());
    }

    public function testAPullRequestHeadWithMainsGatesStartsFromTheirEntryAlsoWhenAnotherKeyHasANewerOne(): void
    {
        $this->givenMainLocks();
        $this->givenMainSaved('of the key', '08:00:00');
        $this->givenMainSaved('newer', '09:00:00', GatesCacheKey::of('gates main had once', self::PLATFORM));
        $this->history->commit('Build work');

        $this->whenTheHeadIsChecked($this->passingRunner());

        self::assertSame(['/input/gates-cache', 'of the key', '120'], $this->warmFrom());
    }

    public function testAHeadBehindAMainThatChangedItsGatesIsKeyedOnMainsBecauseTheJobChecksTheMerge(): void
    {
        $this->givenMainLocks();
        $this->givenMainSaved('before the gates changed', '08:00:00');
        $this->history->commit('Build work');
        $this->history->checkout('main');
        $this->history->commitFile('config/gates/src/Fixer.php', "<?php\n", 'Change a gate on main');
        $this->history->push('main');
        $this->givenMainSaved('after the gates changed', '08:30:00');
        $this->history->checkout('task');

        $this->whenTheHeadIsChecked($this->passingRunner());

        self::assertSame(['/input/gates-cache', 'after the gates changed', '90'], $this->warmFrom());
    }

    public function testAProjectWithoutAnEntryStartsWithoutOneAndStillSavesNothing(): void
    {
        $this->givenMainLocks();
        $this->history->commit('Build work');

        self::assertSame(CheckVerdict::Passed, $this->whenTheHeadIsChecked($this->passingRunner()));

        self::assertSame([], $this->warmFrom());
        self::assertContains('--gates-cache', [...$this->ranCheck()->command]);
        self::assertSame([], $this->entries());
    }

    public function testAConfiguredCommandGetsNoGatesCache(): void
    {
        $this->givenMainLocks();
        $this->givenMainSaved('main', '09:00:00');
        $this->history->commit('Build work');

        $this->whenTheHeadIsChecked($this->passingRunner(), 'make check');

        self::assertSame(['task', '--', 'make check'], array_slice([...$this->ranCheck()->command], 6));
        self::assertNull($this->ranCheck()->kept);
        self::assertCount(2, $this->ranCheck()->inputs);
    }

    public function testTheEntryAJobMountsOutlivesTheSavesOfMainDuringTheJobAndGoesAfterIt(): void
    {
        $this->givenMainLocks();
        $this->givenMainSaved('mounted', '08:00:00');
        $this->history->commit('Build work');
        $commitsDuringTheJob = [];

        $this->whenTheHeadIsChecked($this->passingRunner(function () use (&$commitsDuringTheJob): void {
            foreach (['one' => '09:00:00', 'two' => '09:10:00', 'three' => '09:20:00'] as $commit => $time) {
                $this->givenMainSaved($commit, $time);
            }

            $commitsDuringTheJob = $this->commitsOfTheEntries();
        }));

        self::assertSame(['mounted', 'one', 'two', 'three'], $commitsDuringTheJob);
        $this->givenMainSaved('four', '09:30:00');
        self::assertSame(['two', 'three', 'four'], $this->commitsOfTheEntries());
    }

    public function testTheEntryIsReleasedAlsoWhenTheRunnerThrows(): void
    {
        $this->givenMainLocks();
        $this->givenMainSaved('mounted', '08:00:00');
        $this->history->commit('Build work');

        try {
            $this->whenTheHeadIsChecked($this->passingRunner(static function (): never {
                throw DockerEngineFailed::noSocket('/var/run/docker.sock');
            }));
            self::fail('The runner did not throw.');
        } catch (DockerEngineFailed) {
        }

        foreach (['one' => '09:00:00', 'two' => '09:10:00', 'three' => '09:20:00'] as $commit => $time) {
            $this->givenMainSaved($commit, $time);
        }

        self::assertSame(['one', 'two', 'three'], $this->commitsOfTheEntries());
    }

    public function testAnEntryThatCannotBeReadLeavesTheVerdictAndIsLogged(): void
    {
        $this->givenMainLocks();
        $this->givenMainSaved('main', '09:00:00');
        new Filesystem()->dumpFile($this->entries()[0].'/entry.json', '{');
        $this->history->commit('Build work');

        self::assertSame(CheckVerdict::Passed, $this->whenTheHeadIsChecked($this->passingRunner()));

        self::assertSame([], $this->warmFrom());
        self::assertSame(['A check starts from an empty gates cache, because the saved one could not be read.'], $this->warnings());
    }

    #[TestWith(['gates-caches'], 'the store')]
    #[TestWith(['gates-cache-runs'], 'the folder of the run')]
    public function testAFolderOfTheCacheTheEngineCannotSeeCostsTheWarmStartAndNotTheVerdict(string $unseen): void
    {
        $this->givenMainLocks();
        $this->givenMainSaved('main', '09:00:00');
        $this->history->commit('Build work');

        $verdict = $this->whenTheHeadIsChecked($this->passingRunner($this->refusesMountsUnder($this->history->folder.'/'.$unseen)));

        self::assertSame(CheckVerdict::Passed, $verdict);
        [$refused, $ran] = $this->ranChecks();
        self::assertDirectoryDoesNotExist($refused->kept->hostPath ?? '');
        self::assertNull($ran->kept);
        self::assertCount(2, $ran->inputs);
        self::assertContains('--no-gates-cache', [...$ran->command]);
        self::assertSame(['The container engine refused a check. Its gates cache may be the cause, so the check runs again without one.'], $this->warnings());
    }

    public function testAnEngineThatRefusesTheCheckAlsoWithoutTheCacheFailsIt(): void
    {
        $this->givenMainLocks();
        $this->history->commit('Build work');

        try {
            $this->whenTheHeadIsChecked($this->passingRunner($this->refusesMountsUnder((string) realpath($this->history->mirror))));
            self::fail('The refusal did not reach the caller.');
        } catch (DockerEngineFailed $failure) {
            self::assertStringContainsString('bind source path does not exist', $failure->getMessage());
        }

        self::assertCount(2, $this->ranChecks());
    }

    public function testAnEngineThatFailsOnceTheJobMayHaveRunIsNotGivenItAgain(): void
    {
        $this->givenMainLocks();
        $this->history->commit('Build work');

        try {
            $this->whenTheHeadIsChecked($this->passingRunner(static function (): never {
                throw DockerEngineFailed::refused('containers/abc123/json', 500, 'the disk is full');
            }));
            self::fail('The failure did not reach the caller.');
        } catch (DockerEngineFailed) {
        }

        self::assertCount(1, $this->ranChecks());
    }

    // The real script in the place of the container, so the options and mounts of the orchestrator and what the script reads are proven to fit.
    public function testTheCheckScriptReadsMainsCacheAndNamesItInTheLog(): void
    {
        $this->givenMainLocks();
        $this->history->commitFile('bin/check', "#!/bin/sh\ncat \"\$INTAKT_GATES_CACHE/cs.cache\"\necho 'by the pull request' > \"\$INTAKT_GATES_CACHE/cs.cache\"\n", 'Add the check');
        new Filesystem()->chmod($this->history->work.'/bin/check', 0o755);
        new Process(['git', 'update-index', '--chmod=+x', 'bin/check'], $this->history->work)->mustRun();
        $this->history->commit('Make the check executable');
        $main = $this->history->inMirror('rev-parse', 'main');
        $this->givenMainSaved($main, '09:18:00');

        $log = $this->logOfTheRealScript();

        self::assertStringStartsWith("the analysers start from the gates cache of main's head $main, 42 min old\n", $log);
        self::assertStringEndsWith("\$ bin/check --fast --skip=tests\nsaved by main\n", $log);
        self::assertStringEqualsFile($this->entries()[0].'/cache/cs.cache', "saved by main\n");
        self::assertCount(1, $this->entries());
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

    private function givenMainLocks(): void
    {
        $this->history->checkout('main');
        $this->history->commitFile('composer.lock', "{\"packages\": [], \"packages-dev\": []}\n", 'Lock the packages');
        $this->history->push('main');
        $this->history->startBranch('task', 'main');
    }

    private function givenMainSaved(string $commit, string $time, ?GatesCacheKey $key = null): void
    {
        $saved = $this->history->folder.'/saved';
        new Filesystem()->dumpFile($saved.'/cs.cache', "saved by main\n");
        $key ??= GatesCacheKey::of($this->history->inMirror('ls-tree', '-r', '-z', '--full-tree', 'main', '--', 'composer.lock', 'config/gates'), self::PLATFORM);
        new CheckJobsFor($this->history->folder)->gatesCaches('2026-11-20 '.$time.' UTC')->save($saved, new GatesCacheOrigin((string) realpath($this->history->mirror), $commit, $key));
    }

    /**
     * @return list<string>
     */
    private function entries(): array
    {
        $entries = glob($this->history->folder.'/gates-caches/*/*');

        return false === $entries ? [] : $entries;
    }

    // Leaves all that would make a check of main save its cache, so only the head it ran on keeps the store as it is.
    /**
     * @param ?callable(JobSpec): void $during
     */
    private function passingRunner(?callable $during = null): JobRunner
    {
        return $this->runner(static function (JobSpec $spec) use ($during): JobResult {
            if ($spec->kept instanceof JobKeptFolder) {
                new Filesystem()->dumpFile($spec->kept->hostPath.'/php-cs-fixer-0a1b.cache', "by the pull request\n");
            }

            if (null !== $during) {
                $during($spec);
            }

            return new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of([
                'check-result' => "passed\n",
                'check.log' => self::INSTALLED.self::EVERY_GATE_ENDED,
                'check-step' => strlen(self::INSTALLED)."\n",
                'gates-cache-used' => '',
            ]));
        });
    }

    /**
     * @param callable(JobSpec): JobResult $checks
     */
    private function runner(callable $checks): JobRunner
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(function (JobSpec $spec) use ($checks): JobResult {
            $this->ran[] = $spec;

            return str_starts_with($spec->id->value, 'check-') ? $checks($spec) : new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of(['platform' => self::PLATFORM]));
        });

        return $runner;
    }

    private function whenTheHeadIsChecked(JobRunner $runner, ?string $command = null): ?CheckVerdict
    {
        $job = new CheckJob(new HandBack($this->history->mirror, 'task', $this->history->bundle('main..task'), false, new JobCredentials()), 'job-image', $command, new Paths());
        $outcome = new CheckJobsFor($this->history->folder, logger: $this->logger)->runCheckJob($runner)->run($job);

        return $outcome instanceof CheckJobOutcome ? $outcome->verdict : null;
    }

    private function ranCheck(): JobSpec
    {
        $check = array_last($this->ran);
        self::assertInstanceOf(JobSpec::class, $check);
        self::assertStringStartsWith('check-', $check->id->value);

        return $check;
    }

    /**
     * @return list<string>
     */
    private function warmFrom(): array
    {
        $command = [...$this->ranCheck()->command];
        $option = array_search('--warm-from', $command, true);

        return is_int($option) ? array_slice($command, $option + 1, 3) : [];
    }

    /**
     * @return list<string>
     */
    private function warnings(): array
    {
        $messages = [];

        foreach ($this->logger->cleanLogs() as $log) {
            self::assertIsArray($log);
            self::assertIsString($log[1]);
            $messages[] = $log[1];
        }

        return $messages;
    }

    /**
     * @return list<string>
     */
    private function commitsOfTheEntries(): array
    {
        return array_map(static function (string $entry): string {
            $record = json_decode(new Filesystem()->readFile($entry.'/entry.json'), true);
            self::assertIsArray($record);
            self::assertIsString($record['commit']);

            return $record['commit'];
        }, $this->entries());
    }

    // Worded as the engine words it, because an engine on another host refuses a container over a bind source it lacks.
    /**
     * @return Closure(JobSpec): void
     */
    private function refusesMountsUnder(string $folder): Closure
    {
        return static function (JobSpec $spec) use ($folder): void {
            $sources = [...array_map(static fn (JobInput $input): string => $input->hostPath, $spec->inputs), $spec->kept->hostPath ?? ''];
            $missing = array_find($sources, static fn (string $source): bool => str_starts_with($source, $folder));

            if (null !== $missing) {
                throw DockerEngineFailed::refused('containers/create', 400, 'invalid mount config for type "bind": bind source path does not exist: '.$missing);
            }
        };
    }

    /**
     * @return list<JobSpec>
     */
    private function ranChecks(): array
    {
        return array_values(array_filter($this->ran, static fn (JobSpec $spec): bool => str_starts_with($spec->id->value, 'check-')));
    }

    private function logOfTheRealScript(): string
    {
        $output = $this->history->folder.'/output';
        // A composer that installs nothing, because the job's own would reach the network.
        new Filesystem()->dumpFile($this->history->folder.'/shim/composer', "#!/bin/sh\n");
        new Filesystem()->chmod($this->history->folder.'/shim/composer', 0o755);
        new Filesystem()->mkdir([$output, $this->history->folder.'/job']);

        $this->whenTheHeadIsChecked($this->runner(function (JobSpec $spec) use ($output): JobResult {
            $mounts = [];

            foreach ($spec->inputs as $input) {
                $mounts[$input->containerPath] = $input->hostPath;
            }

            $run = new Process(array_map(static fn (string $argument): string => $mounts[$argument] ?? $argument, [...$spec->command]), null, [
                'PATH' => $this->history->folder.'/shim:'.getenv('PATH'),
                'HOME' => $this->history->folder.'/job',
                'TMPDIR' => $this->history->folder.'/job',
                'INTAKT_JOB_OUTPUT' => $output,
                'INTAKT_JOB_KEPT' => $spec->kept->hostPath ?? '',
            ]);
            $run->run();

            return new JobResult(new JobEnd(JobCause::Exited, (int) $run->getExitCode()), OutputFiles::of(['check-result' => new Filesystem()->readFile($output.'/check-result')]));
        }));

        return new Filesystem()->readFile($output.'/check.log');
    }
}
