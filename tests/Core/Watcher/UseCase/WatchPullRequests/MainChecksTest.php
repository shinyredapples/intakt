<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use DateTimeImmutable;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\MainChecks;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowCheckDetails;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowCheckIssue;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowCheckLedger;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowMainChecks;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchedProject;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherEventNotRecorded;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\AuthorTrust;
use Intakt\Plugin\Forge\Contract\ChangeTexts;
use Intakt\Plugin\Forge\Contract\CheckTestReports;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\MainCheckAlerts;
use Intakt\Plugin\Forge\Contract\MainCheckDuration;
use Intakt\Plugin\Forge\Contract\MainCheckDurations;
use Intakt\Plugin\Forge\Contract\MainCiRun;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordingLogger;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\Exception\LockReleasingException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[CoversClass(MainChecks::class)]
#[UsesClass(WatcherLedger::class)]
#[UsesClass(SlowMainChecks::class)]
#[UsesClass(WatchedProject::class)]
#[UsesClass(ChangeSource::class)]
#[UsesClass(MainCiRun::class)]
#[UsesClass(MainCheckDuration::class)]
#[UsesClass(WatcherEventNotRecorded::class)]
final class MainChecksTest extends TestCase
{
    private const string WARNING = 'The check durations of the main branch of {project} stay as recorded until the next tick, because they could not be read or recorded.';

    private LockFactory $locks;

    private RecordingLogger $logger;

    /** @var list<int> */
    private array $reads = [];

    public function testTheRunsAreListedOnTheProjectsBaseBranch(): void
    {
        $branches = [];
        $durations = self::createStub(MainCheckDurations::class);
        $durations->method('completedRunsOn')->willReturnCallback(static function (string $project, string $branch) use (&$branches): array {
            $branches[] = [$project, $branch];

            return [];
        });

        $this->checks($durations, new InMemoryLedger())->recordNewOf($this->project('trunk'));

        self::assertSame([['alpha', 'trunk']], $branches);
    }

    public function testAnAttemptAlreadyRecordedIsNotReadAgain(): void
    {
        $ledger = new InMemoryLedger();
        new WatcherLedger($ledger)->mainCheckMeasured('alpha', new MainCiRun(30, 1), null);

        $this->checks($this->durationsOf(new MainCiRun(31, 1), new MainCiRun(30, 1)), $ledger)->recordNewOf($this->project());

        self::assertSame([[31], 2], [$this->reads, $ledger->count()]);
    }

    // The rerun's attempt is another subject, so a rerun of a recorded run is measured too.
    public function testANewAttemptOfARecordedRunIsReadAndRecorded(): void
    {
        $ledger = new InMemoryLedger();
        new WatcherLedger($ledger)->mainCheckMeasured('alpha', new MainCiRun(30, 1), null);

        $this->checks($this->durationsOf(new MainCiRun(30, 2)), $ledger)->recordNewOf($this->project());

        self::assertSame([[30], ['main-check:5:alpha:30:1', 'main-check:5:alpha:30:2']], [$this->reads, $ledger->subjects()]);
    }

    public function testATickThatFindsTheProjectsLockHeldReadsAndRecordsNothing(): void
    {
        $held = $this->locks->createLock('watcher-main-checks-'.hash('sha256', 'alpha'));
        self::assertTrue($held->acquire(false));
        $ledger = new InMemoryLedger();

        $this->checks($this->durationsOf(new MainCiRun(30, 1)), $ledger)->recordNewOf($this->project());

        self::assertSame([[], 0, []], [$this->reads, $ledger->count(), $this->logger->logged]);
    }

    public function testTheLockIsFreeAgainAfterATick(): void
    {
        $this->checks($this->durationsOf(), new InMemoryLedger())->recordNewOf($this->project());

        self::assertTrue($this->locks->createLock('watcher-main-checks-'.hash('sha256', 'alpha'))->acquire(false));
    }

    public function testARateLimitedReadIsLoggedAndRecordsNothing(): void
    {
        $durations = self::createStub(MainCheckDurations::class);
        $durations->method('completedRunsOn')->willThrowException(new ForgeRateLimited(new DateTimeImmutable('2026-11-02T11:00:00+00:00')));
        $ledger = new InMemoryLedger();

        $this->checks($durations, $ledger)->recordNewOf($this->project());

        self::assertSame([0, [self::WARNING]], [$ledger->count(), array_column($this->logger->logged, 0)]);
    }

    public function testALineTheLedgerRefusesIsLoggedInsteadOfFailingTheTick(): void
    {
        $this->checks($this->durationsOf(new MainCiRun(30, 1)), new InMemoryLedger(0))->recordNewOf($this->project());

        self::assertSame([[30], [self::WARNING]], [$this->reads, array_column($this->logger->logged, 0)]);
    }

    public function testAnAttemptTheListingNamesTwiceIsReadAndRecordedOnce(): void
    {
        $ledger = new InMemoryLedger();

        $this->checks($this->durationsOf(new MainCiRun(30, 1), new MainCiRun(30, 1)), $ledger)->recordNewOf($this->project());

        self::assertSame([[30], ['main-check:5:alpha:30:1']], [$this->reads, $ledger->subjects()]);
    }

    public function testAnAttemptWhoseJobsCannotBeReadStaysUnrecordedAndTheOlderAttemptsAreStillRecorded(): void
    {
        $durations = self::createStub(MainCheckDurations::class);
        $durations->method('completedRunsOn')->willReturn([new MainCiRun(31, 1), new MainCiRun(30, 1)]);
        $durations->method('checkOf')->willReturnCallback(static fn (string $project, MainCiRun $run): MainCheckDuration => 31 === $run->id ? throw new ForgeReadFailed('GitHub answered without "name".') : new MainCheckDuration(new DateTimeImmutable('2026-11-02T09:30:00+00:00'), 900));
        $ledger = new InMemoryLedger();

        $this->checks($durations, $ledger)->recordNewOf($this->project());

        self::assertSame([['main-check:5:alpha:30:1'], [self::WARNING]], [$ledger->subjects(), array_column($this->logger->logged, 0)]);
    }

    public function testARateLimitedReadOfAnAttemptStopsTheReadsOfTheOlderAttempts(): void
    {
        $durations = self::createStub(MainCheckDurations::class);
        $durations->method('completedRunsOn')->willReturn([new MainCiRun(31, 1), new MainCiRun(30, 1)]);
        $durations->method('checkOf')->willReturnCallback(function (string $project, MainCiRun $run): never {
            $this->reads[] = $run->id;

            throw new ForgeRateLimited(new DateTimeImmutable('2026-11-02T11:00:00+00:00'));
        });
        $ledger = new InMemoryLedger();

        $this->checks($durations, $ledger)->recordNewOf($this->project());

        self::assertSame([[31], 0, [self::WARNING]], [$this->reads, $ledger->count(), array_column($this->logger->logged, 0)]);
    }

    public function testALockThatCannotBeGivenBackIsLoggedAndTheAttemptStaysRecorded(): void
    {
        $ledger = new InMemoryLedger();
        $checks = new MainChecks($this->durationsOf(new MainCiRun(30, 1)), new WatcherLedger($ledger), new LockFactory(new ReleaseFailingStore()), $this->logger, $this->slowChecks($ledger));

        $checks->recordNewOf($this->project());

        self::assertSame([1, [self::WARNING]], [$ledger->count(), array_column($this->logger->logged, 0)]);
        self::assertInstanceOf(LockReleasingException::class, $this->logger->logged[0][1]['exception'] ?? null);
    }

    protected function setUp(): void
    {
        $this->locks = new LockFactory(new InMemoryStore());
        $this->logger = new RecordingLogger();
    }

    private function durationsOf(MainCiRun ...$runs): MainCheckDurations
    {
        $durations = self::createStub(MainCheckDurations::class);
        $durations->method('completedRunsOn')->willReturn($runs);
        $durations->method('checkOf')->willReturnCallback(function (string $project, MainCiRun $run): MainCheckDuration {
            $this->reads[] = $run->id;

            return new MainCheckDuration(new DateTimeImmutable('2026-11-02T09:30:00+00:00'), 900);
        });

        return $durations;
    }

    private function checks(MainCheckDurations $durations, InMemoryLedger $ledger): MainChecks
    {
        return new MainChecks($durations, new WatcherLedger($ledger), $this->locks, $this->logger, $this->slowChecks($ledger));
    }

    // Under the warning in every test here, so no test files an issue; `SlowMainChecksTest` covers the issue.
    private function slowChecks(InMemoryLedger $ledger): SlowMainChecks
    {
        return new SlowMainChecks(new SlowCheckIssue(self::createStub(MainCheckAlerts::class), new SlowCheckLedger($ledger), $this->locks, $this->logger), new SlowCheckDetails(self::createStub(CheckTestReports::class), $this->logger), new SlowCheckLedger($ledger), $this->logger);
    }

    private function project(string $base = 'main'): WatchedProject
    {
        return new WatchedProject('alpha', new ChangeSource('repo', $base), 'Review it.', self::createStub(ChangeTexts::class), self::createStub(AuthorTrust::class));
    }
}
