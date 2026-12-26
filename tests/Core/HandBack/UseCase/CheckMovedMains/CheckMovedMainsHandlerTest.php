<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\HandBack\UseCase\CheckMovedMains;

use Intakt\Core\Git\Contract\BuildCheckout;
use Intakt\Core\Git\Contract\BuildCheckoutFailed;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\HandBack\Domain\GatesCacheKey;
use Intakt\Core\HandBack\Domain\GatesCacheOrigin;
use Intakt\Core\HandBack\Infrastructure\GatesCaches;
use Intakt\Core\HandBack\UseCase\CheckHandBack\RepositoryGit;
use Intakt\Core\HandBack\UseCase\CheckMainHead\CheckMainHead;
use Intakt\Core\HandBack\UseCase\CheckMovedMains\CheckMovedMains;
use Intakt\Core\HandBack\UseCase\CheckMovedMains\CheckMovedMainsHandler;
use Intakt\Core\HandBack\UseCase\CheckMovedMains\MovedMainCheck;
use Intakt\Core\HandBack\UseCase\RunCheckJob\CheckedHead;
use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Contract\JobCause;
use Intakt\Core\Job\Contract\JobEnd;
use Intakt\Core\Job\Contract\JobEventNotRecorded;
use Intakt\Core\Job\Contract\JobKeptFolder;
use Intakt\Core\Job\Contract\JobResult;
use Intakt\Core\Job\Contract\JobRunner;
use Intakt\Core\Job\Contract\JobSpec;
use Intakt\Plugin\Gate\Contract\Gate;
use Intakt\Plugin\GitHubForge\Contract\ConfiguredRepositories;
use Intakt\Plugin\PhpGate\Infrastructure\PhpGate;
use Intakt\Tests\Core\HandBack\BuildHistory;
use Intakt\Tests\Core\HandBack\CheckJobsFor;
use Intakt\Tests\Core\Job\OutputFiles;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Filesystem\Filesystem;
use Throwable;

#[CoversClass(CheckMovedMainsHandler::class)]
#[CoversClass(MovedMainCheck::class)]
#[CoversClass(CheckMainHead::class)]
#[UsesClass(CheckMovedMains::class)]
#[UsesClass(CheckedHead::class)]
#[UsesClass(GatesCacheKey::class)]
#[UsesClass(GatesCacheOrigin::class)]
#[UsesClass(GatesCaches::class)]
#[UsesClass(PhpGate::class)]
final class CheckMovedMainsHandlerTest extends TestCase
{
    private const string INSTALLED = "\$ composer install\n";

    private const string EVERY_GATE_ENDED = "{\"gate\":\"cs\",\"ok\":true}\n{\"gate\":\"rector\",\"ok\":true}\n{\"gate\":\"phpstan\",\"ok\":true}\n";

    private const string RED_PHPSTAN = "{\"gate\":\"cs\",\"ok\":true}\n{\"gate\":\"rector\",\"ok\":true}\n{\"gate\":\"phpstan\",\"ok\":false}\n{\"result\":\"fail\",\"failed\":[\"phpstan\"]}\n";

    private BuildHistory $history;

    private BufferingLogger $logger;

    /** @var array<array-key, string> */
    private array $images = ['alpha' => 'job-image'];

    /** @var array<array-key, string> */
    private array $repositories = ['alpha' => 'acme/alpha', 'beta' => 'acme/beta'];

    /** @var list<string> */
    private array $updated = [];

    /** @var list<string> */
    private array $checked = [];

    public function testAMovedMainWithTheNewestEntryBehindItStartsOneCheckOfMainsHead(): void
    {
        $this->givenAnEntryOf($this->givenMainLocks());
        $moved = $this->whenMainMoves('First change');

        $this->look($this->passing());

        self::assertSame([$moved], $this->checked);
        self::assertSame(['alpha from https://github.com/acme/alpha'], $this->updated);
        self::assertContains($moved, $this->commitsInTheStore());
    }

    public function testAProjectWithoutAnEntryGetsItsFirstCheck(): void
    {
        $main = $this->givenMainLocks();

        $this->look($this->passing());

        self::assertSame([$main], $this->checked);
        self::assertSame([$main], $this->commitsInTheStore());
    }

    public function testACurrentEntryStartsNoCheck(): void
    {
        $this->givenAnEntryOf($this->givenMainLocks());

        $this->look($this->passing());

        self::assertSame([], $this->checked);
    }

    // Forced order, because a second look overlaps a check only while its job runs.
    public function testNoSecondCheckStartsWhileOneRuns(): void
    {
        $main = $this->givenMainLocks();
        $lookedAgain = 0;

        $this->look($this->runner(function () use (&$lookedAgain): JobResult {
            ++$lookedAgain;
            $moved = $this->whenMainMoves('Main moves during the check');
            $this->look($this->passing());
            self::assertNotContains($moved, $this->checked);

            return self::checkEndedWith(self::EVERY_GATE_ENDED, "passed\n");
        }));

        self::assertSame(1, $lookedAgain);
        self::assertSame([$main], $this->checked);
        self::assertCount(1, $this->updated);
    }

    public function testAMainThatMovedDuringItsCheckIsCheckedAtTheNextLook(): void
    {
        $main = $this->givenMainLocks();
        $moved = '';
        $this->look($this->runner(function () use (&$moved): JobResult {
            $moved = $this->whenMainMoves('Main moves during the check');

            return self::checkEndedWith(self::EVERY_GATE_ENDED, "passed\n");
        }));

        $this->look($this->passing());

        self::assertSame([$main, $moved], $this->checked);
    }

    public function testTheCacheFollowsAMainWithAGateThatStaysRed(): void
    {
        $first = $this->givenMainLocks();
        $this->look($this->red());
        $this->look($this->red());
        // A change of the gates, so the second entry has a key of its own beside the first one saved at the same fixed time.
        $second = $this->history->commitFile('config/gates/rules.php', "<?php\n", 'Still red');
        $this->history->push('main');

        $this->look($this->red());
        $this->look($this->red());

        self::assertSame([$first, $second], $this->checked);
        self::assertEqualsCanonicalizing([$first, $second], $this->commitsInTheStore());
    }

    public function testAHeadWhoseCheckSavedNothingIsNotCheckedAgainUntilMainMoves(): void
    {
        $first = $this->givenMainLocks();
        $this->look($this->stoppedEarly());
        $this->look($this->stoppedEarly());
        self::assertSame([$first], $this->checked);

        $second = $this->whenMainMoves('Next change');
        $this->look($this->stoppedEarly());

        self::assertSame([$first, $second], $this->checked);
        self::assertSame([], $this->commitsInTheStore());
    }

    public function testAHeadWhoseJobNeverStartedIsCheckedAtTheNextLook(): void
    {
        $main = $this->givenMainLocks();
        $this->look($this->runner(static fn (): never => throw DockerEngineFailed::noSocket('/var/run/docker.sock')));
        self::assertSame(['warning'], $this->levels());

        $this->look($this->passing());

        self::assertSame([$main, $main], $this->checked);
        self::assertSame([$main], $this->commitsInTheStore());
    }

    public function testAHeadWhoseJobRanInFullButWasNotRecordedIsNotCheckedAgain(): void
    {
        $main = $this->givenMainLocks();
        $this->look($this->runner(static fn (): never => throw JobEventNotRecorded::for('job_ended', 'the disk is full')));
        self::assertSame(['warning'], $this->levels());

        $this->look($this->passing());

        self::assertSame([$main], $this->checked);
    }

    // Tested, because a landing makes a checked branch head main's own commit, and a branch's check saves no entry.
    public function testABranchChecksStoredResultForMainsCommitDoesNotCountAsACheckOfMain(): void
    {
        $main = $this->givenMainLocks();
        $jobs = new CheckJobsFor($this->history->folder);
        (void) $jobs->headInJob($this->passing())->run(new CheckedHead((string) realpath($this->history->mirror), $main, 'job-image', null, ['/input/handback.bundle', 'task']));
        self::assertSame([], $this->commitsInTheStore());
        $this->checked = [];

        $this->look($this->passing());

        self::assertSame([$main], $this->checked);
    }

    public function testAGateWithoutAGatesCacheStartsNoCheckAndFetchesNothing(): void
    {
        $this->givenMainLocks();
        $gate = self::createStub(Gate::class);
        $gate->method('gatesCacheStep')->willReturn(null);

        $this->look($this->passing(), $gate);

        self::assertSame([[], []], [$this->checked, $this->updated]);
    }

    public function testAProjectWithoutARepositoryOnTheForgeIsLeftAlone(): void
    {
        $this->givenMainLocks();
        $this->repositories = [];

        $this->look($this->passing());

        self::assertSame([[], []], [$this->checked, $this->updated]);
    }

    public function testAMainWithoutALockFileIsNotCheckedBecauseItsCheckCouldSaveNothing(): void
    {
        $this->look($this->passing());

        self::assertSame([], $this->checked);
        self::assertCount(1, $this->updated);
    }

    /**
     * @return iterable<string, array{Throwable}>
     */
    public static function failuresOfAProject(): iterable
    {
        yield 'a fetch that fails' => [BuildCheckoutFailed::because(new RuntimeException('the remote did not answer'))];
        yield 'anything else' => [new RuntimeException('a surprise')];
    }

    #[DataProvider('failuresOfAProject')]
    public function testAProjectThatCannotBeCheckedIsLoggedAndTheNextOneIsStillChecked(Throwable $failure): void
    {
        $main = $this->givenMainLocks();
        $this->images = ['alpha' => 'job-image', 'beta' => 'job-image'];

        $this->look($this->passing(), failures: ['alpha' => $failure]);

        self::assertSame([$main], $this->checked);
        $logs = $this->logger->cleanLogs();
        self::assertIsArray($logs[0]);
        self::assertSame('warning', $logs[0][0]);
        self::assertIsArray($logs[0][2]);
        self::assertSame(['alpha', $failure->getMessage()], [$logs[0][2]['project'], $logs[0][2]['reason']]);
        self::assertCount(2, $logs);
    }

    // Tested, because PHP keeps an all-digit array key as an integer, which a string parameter refuses under strict types.
    public function testAProjectWithAnAllDigitNameIsCheckedAndTheNextOneIsLookedAt(): void
    {
        $main = $this->givenMainLocks();
        $this->images = ['2048' => 'job-image', 'beta' => 'job-image'];
        $this->repositories['2048'] = 'acme/numbers';

        $this->look($this->passing());

        self::assertSame([$main], $this->checked);
        self::assertSame(['2048 from https://github.com/acme/numbers', 'beta from https://github.com/acme/beta'], $this->updated);
    }

    public function testAStoreThatTakesNoWriteStartsNoCheckBecauseItCouldNotKeepTheCacheEither(): void
    {
        $this->givenMainLocks();
        new Filesystem()->dumpFile($this->history->folder.'/gates-caches', "a file where the store goes\n");

        $this->look($this->passing());

        self::assertSame([], $this->checked);
        self::assertSame(['warning'], $this->levels());
    }

    public function testTheLogNamesTheCheckedHeadAndItsVerdict(): void
    {
        $main = $this->givenMainLocks();

        $this->look($this->red());

        $log = $this->logger->cleanLogs()[0];
        self::assertIsArray($log);
        self::assertSame(['info', ['project' => 'alpha', 'head' => $main, 'verdict' => 'failed']], [$log[0], $log[2]]);
    }

    protected function setUp(): void
    {
        $this->history = new BuildHistory();
        $this->logger = new BufferingLogger();
    }

    protected function tearDown(): void
    {
        $this->logger->cleanLogs();
        $this->history->remove();
    }

    private static function checkEndedWith(string $gateOutput, string $result): JobResult
    {
        return new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of([
            'check.log' => self::INSTALLED.$gateOutput,
            'check-step' => strlen(self::INSTALLED)."\n",
            'check-result' => $result,
            'gates-cache-used' => '',
        ]));
    }

    private function givenMainLocks(): string
    {
        $this->history->checkout('main');
        $main = $this->history->commitFile('composer.lock', "{\"packages\": [], \"packages-dev\": []}\n", 'Lock the packages');
        $this->history->push('main');

        return $main;
    }

    private function givenAnEntryOf(string $commit): void
    {
        $saved = $this->history->folder.'/saved';
        new Filesystem()->dumpFile($saved.'/cs.cache', "saved before\n");
        new CheckJobsFor($this->history->folder)->gatesCaches('2026-11-20 09:00:00 UTC')->save($saved, new GatesCacheOrigin((string) realpath($this->history->mirror), $commit, GatesCacheKey::of('gates', '8.5.12')));
    }

    private function whenMainMoves(string $message): string
    {
        $moved = $this->history->commit($message);
        $this->history->push('main');

        return $moved;
    }

    private function passing(): JobRunner
    {
        return $this->runner(static fn (): JobResult => self::checkEndedWith(self::EVERY_GATE_ENDED, "passed\n"));
    }

    // A handler of its own each time, with its own lock handles, because two workers share the lock folder and nothing else.
    /**
     * @param array<string, Throwable> $failures
     */
    private function look(JobRunner $runner, Gate $gate = new PhpGate(), array $failures = []): void
    {
        $jobs = new CheckJobsFor($this->history->folder, logger: $this->logger);
        $git = new RepositoryGit(new HardenedGit());
        $check = new MovedMainCheck($gate, $this->configured(), $this->checkout($failures), new CheckMainHead($git, $jobs->headInJob($runner, $gate)), $git, $jobs->gatesCaches('2026-11-20 10:00:00 UTC'), $this->logger);

        new CheckMovedMainsHandler($this->images, $check, $jobs->locks(), $this->logger)();
    }

    private function configured(): ConfiguredRepositories
    {
        $configured = self::createStub(ConfiguredRepositories::class);
        $configured->method('nameOf')->willReturnCallback(fn (string $project): ?string => $this->repositories[$project] ?? null);

        return $configured;
    }

    /**
     * @param array<string, Throwable> $failures
     */
    private function checkout(array $failures): BuildCheckout
    {
        $checkout = self::createStub(BuildCheckout::class);
        $checkout->method('mirrorOf')->willReturn($this->history->mirror);
        $checkout->method('updateMirror')->willReturnCallback(function (string $project, string $remote) use ($failures): void {
            if (isset($failures[$project])) {
                throw $failures[$project];
            }

            $this->updated[] = $project.' from '.$remote;
        });

        return $checkout;
    }

    private function red(): JobRunner
    {
        return $this->runner(static fn (): JobResult => self::checkEndedWith(self::RED_PHPSTAN, "failed 1\n"));
    }

    private function stoppedEarly(): JobRunner
    {
        return $this->runner(static fn (): JobResult => self::checkEndedWith("{\"error\":\"missing tools\"}\n", "failed 2\n"));
    }

    /**
     * @param callable(): JobResult $check
     */
    private function runner(callable $check): JobRunner
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(function (JobSpec $spec) use ($check): JobResult {
            if (!str_starts_with($spec->id->value, 'check-')) {
                return new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of(['platform' => '8.5.12']));
            }

            $this->checked[] = substr($spec->id->value, strlen('check-'));

            if ($spec->kept instanceof JobKeptFolder) {
                new Filesystem()->dumpFile($spec->kept->hostPath.'/php-cs-fixer-0a1b.cache', "results\n");
            }

            return $check();
        });

        return $runner;
    }

    /**
     * @return list<string>
     */
    private function commitsInTheStore(): array
    {
        $records = glob($this->history->folder.'/gates-caches/*/*/entry.json');
        self::assertIsArray($records);

        return array_map(static function (string $record): string {
            $entry = json_decode(new Filesystem()->readFile($record), true);
            self::assertIsArray($entry);
            self::assertIsString($entry['commit']);

            return $entry['commit'];
        }, $records);
    }

    /**
     * @return list<string>
     */
    private function levels(): array
    {
        return array_values(array_map(static function (mixed $log): string {
            self::assertIsArray($log);
            self::assertIsString($log[0]);

            return $log[0];
        }, $this->logger->cleanLogs()));
    }
}
