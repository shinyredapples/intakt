<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\FindChangedPullRequests;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\SeenListings;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\PullRequestAttempt;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\PullRequestChecks;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowCheckDetails;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowCheckIssue;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowCheckLedger;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowPullRequestChecks;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchedProject;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherEventNotRecorded;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\AuthorTrust;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ChangeTexts;
use Intakt\Plugin\Forge\Contract\CheckTestReports;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\MainCheckAlerts;
use Intakt\Plugin\Forge\Contract\MainCheckDuration;
use Intakt\Plugin\Forge\Contract\MainCheckDurations;
use Intakt\Plugin\Forge\Contract\MainCiRun;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordedForge;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordingLogger;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Exception\LockReleasingException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[Group('persistence')]
#[CoversClass(PullRequestChecks::class)]
#[CoversClass(PullRequestAttempt::class)]
#[UsesClass(WatcherLedger::class)]
#[UsesClass(WatchedProject::class)]
#[UsesClass(ChangeSource::class)]
#[UsesClass(MainCiRun::class)]
#[UsesClass(MainCheckDuration::class)]
#[UsesClass(WatcherEventNotRecorded::class)]
#[UsesClass(FindChangedPullRequests::class)]
#[UsesClass(SeenListings::class)]
#[UsesClass(OpenChange::class)]
final class PullRequestChecksTest extends KernelTestCase
{
    private const string NOT_SCHEDULED = 'The check durations of pull request {change} of {project} are not listed in this tick, because the time of its next listing could not be saved.';

    private const string WARNING = 'The check durations of the open pull requests of {project} stay as recorded until the next tick, because they could not be read or recorded.';

    private EntityManagerInterface $entities;

    private LockFactory $locks;

    private RecordingLogger $logger;

    /** @var list<int> */
    private array $reads = [];

    private int $listings = 0;

    private MockClock $clock;

    private CacheItemPoolInterface $listingPool;

    public function testEachOpenPullRequestsCompletedCheckIsRecordedWithItsPullRequestAndHead(): void
    {
        $this->open(RecordedForge::change('7', 'a', '2026-11-02T09:00:00Z'));
        $ledger = new InMemoryLedger();

        $this->checks($this->durationsOf(['7' => [new MainCiRun(52, 2)]]), $ledger)->recordNewOf($this->project());

        self::assertSame([['project' => 'alpha', 'change' => '7', 'head' => str_repeat('a', 40), 'run' => 52, 'attempt' => 2, 'completed_at' => '2026-11-02T09:30:00+00:00', 'seconds' => 1200]], $ledger->payloads());
        self::assertSame(['pull-request-check:5:alpha:1:7:52:2'], $ledger->subjects());
    }

    public function testAProjectWithoutOpenPullRequestsReadsNothing(): void
    {
        $listed = [];
        $durations = self::createStub(MainCheckDurations::class);
        $durations->method('completedRunsOfChange')->willReturnCallback(static function (string $project, OpenChange $change) use (&$listed): array {
            $listed[] = $change->id->value;

            return [];
        });

        $this->checks($durations, new InMemoryLedger())->recordNewOf($this->project());

        self::assertSame([], $listed);
    }

    public function testAnAttemptAlreadyRecordedIsNotReadAgain(): void
    {
        $change = RecordedForge::change('7', 'a', '2026-11-02T09:00:00Z');
        $this->open($change);
        $ledger = new InMemoryLedger();
        new WatcherLedger($ledger)->pullRequestCheckMeasured(new PullRequestAttempt('alpha', $change, new MainCiRun(51, 1)), null);

        $this->checks($this->durationsOf(['7' => [new MainCiRun(52, 1), new MainCiRun(51, 1)]]), $ledger)->recordNewOf($this->project());

        self::assertSame([[52], 2], [$this->reads, $ledger->count()]);
    }

    public function testAnAttemptTheListingNamesTwiceIsReadAndRecordedOnce(): void
    {
        $this->open(RecordedForge::change('7', 'a', '2026-11-02T09:00:00Z'));
        $ledger = new InMemoryLedger();

        $this->checks($this->durationsOf(['7' => [new MainCiRun(52, 1), new MainCiRun(52, 1)]]), $ledger)->recordNewOf($this->project());

        self::assertSame([[52], ['pull-request-check:5:alpha:1:7:52:1']], [$this->reads, $ledger->subjects()]);
    }

    public function testARunTheForgeAssociatesWithTwoOpenPullRequestsIsRecordedForEachOfThem(): void
    {
        $this->open(RecordedForge::change('7', 'a', '2026-11-02T09:00:00Z'), RecordedForge::change('8', 'a', '2026-11-02T09:00:00Z'));
        $ledger = new InMemoryLedger();

        $this->checks($this->durationsOf(['7' => [new MainCiRun(52, 1)], '8' => [new MainCiRun(52, 1)]]), $ledger)->recordNewOf($this->project());

        self::assertSame([['7', '8'], ['pull-request-check:5:alpha:1:7:52:1', 'pull-request-check:5:alpha:1:8:52:1']], [array_column($ledger->payloads(), 'change'), $ledger->subjects()]);
    }

    public function testAnAttemptWithoutACheckJobIsRecordedWithoutADuration(): void
    {
        $this->open(RecordedForge::change('7', 'a', '2026-11-02T09:00:00Z'));
        $durations = self::createStub(MainCheckDurations::class);
        $durations->method('completedRunsOfChange')->willReturn([new MainCiRun(52, 1)]);
        $durations->method('checkOf')->willReturn(null);
        $ledger = new InMemoryLedger();

        $this->checks($durations, $ledger)->recordNewOf($this->project());

        self::assertSame([[null, null]], array_map(static fn (array $line): array => [$line['completed_at'], $line['seconds']], $ledger->payloads()));
    }

    public function testAPullRequestWhoseRunsCannotBeListedDoesNotHoldBackTheOthers(): void
    {
        $this->open(RecordedForge::change('7', 'a', '2026-11-02T09:00:00Z'), RecordedForge::change('8', 'b', '2026-11-02T09:00:00Z'), RecordedForge::change('9', 'c', '2026-11-02T09:00:00Z'));
        $durations = self::createStub(MainCheckDurations::class);
        $durations->method('completedRunsOfChange')->willReturnCallback(static fn (string $project, OpenChange $change): array => match ($change->id->value) {
            '7' => throw new ForgeReadFailed('GitHub listed more "workflow_runs" than one page for one head.'),
            '8' => throw ChangeNotFound::named($change->id),
            default => [new MainCiRun(53, 1)],
        });
        $durations->method('checkOf')->willReturn(new MainCheckDuration(new DateTimeImmutable('2026-11-02T09:30:00+00:00'), 1200));
        $ledger = new InMemoryLedger();

        $this->checks($durations, $ledger)->recordNewOf($this->project());

        self::assertSame([['pull-request-check:5:alpha:1:9:53:1'], [self::WARNING, self::WARNING]], [$ledger->subjects(), array_column($this->logger->logged, 0)]);
    }

    public function testAnAttemptWhoseJobsCannotBeReadStaysUnrecordedAndTheOlderAttemptsAreStillRecorded(): void
    {
        $this->open(RecordedForge::change('7', 'a', '2026-11-02T09:00:00Z'));
        $durations = self::createStub(MainCheckDurations::class);
        $durations->method('completedRunsOfChange')->willReturn([new MainCiRun(52, 1), new MainCiRun(51, 1)]);
        $durations->method('checkOf')->willReturnCallback(static fn (string $project, MainCiRun $run): MainCheckDuration => 52 === $run->id ? throw new ForgeReadFailed('GitHub answered without "name".') : new MainCheckDuration(new DateTimeImmutable('2026-11-02T09:30:00+00:00'), 1200));
        $ledger = new InMemoryLedger();

        $this->checks($durations, $ledger)->recordNewOf($this->project());

        self::assertSame([['pull-request-check:5:alpha:1:7:51:1'], [self::WARNING]], [$ledger->subjects(), array_column($this->logger->logged, 0)]);
    }

    public function testARateLimitedListingStopsTheReadsOfTheOtherPullRequests(): void
    {
        $this->open(RecordedForge::change('7', 'a', '2026-11-02T09:00:00Z'), RecordedForge::change('8', 'b', '2026-11-02T09:00:00Z'));
        $listed = [];
        $durations = self::createStub(MainCheckDurations::class);
        $durations->method('completedRunsOfChange')->willReturnCallback(static function (string $project, OpenChange $change) use (&$listed): never {
            $listed[] = $change->id->value;

            throw new ForgeRateLimited(new DateTimeImmutable('2026-11-02T11:00:00+00:00'));
        });

        $this->checks($durations, new InMemoryLedger())->recordNewOf($this->project());

        self::assertSame([['7'], [self::WARNING]], [$listed, array_column($this->logger->logged, 0)]);
    }

    public function testALineTheLedgerRefusesIsLoggedInsteadOfFailingTheTick(): void
    {
        $this->open(RecordedForge::change('7', 'a', '2026-11-02T09:00:00Z'));

        $this->checks($this->durationsOf(['7' => [new MainCiRun(52, 1)]]), new InMemoryLedger(0))->recordNewOf($this->project());

        self::assertSame([[52], [self::WARNING]], [$this->reads, array_column($this->logger->logged, 0)]);
    }

    public function testATickThatFindsTheProjectsLockHeldReadsAndRecordsNothing(): void
    {
        $this->open(RecordedForge::change('7', 'a', '2026-11-02T09:00:00Z'));
        $held = $this->locks->createLock('watcher-pull-request-checks-'.hash('sha256', 'alpha'));
        self::assertTrue($held->acquire(false));
        $ledger = new InMemoryLedger();

        $this->checks($this->durationsOf(['7' => [new MainCiRun(52, 1)]]), $ledger)->recordNewOf($this->project());

        self::assertSame([[], 0, []], [$this->reads, $ledger->count(), $this->logger->logged]);
    }

    public function testTheLockIsFreeAgainAfterATick(): void
    {
        $this->checks($this->durationsOf([]), new InMemoryLedger())->recordNewOf($this->project());

        self::assertTrue($this->locks->createLock('watcher-pull-request-checks-'.hash('sha256', 'alpha'))->acquire(false));
    }

    public function testALockThatCannotBeGivenBackIsLoggedAndTheAttemptStaysRecorded(): void
    {
        $this->open(RecordedForge::change('7', 'a', '2026-11-02T09:00:00Z'));
        $ledger = new InMemoryLedger();
        $this->locks = new LockFactory(new ReleaseFailingStore());

        $this->checks($this->durationsOf(['7' => [new MainCiRun(52, 1)]]), $ledger)->recordNewOf($this->project());

        self::assertSame([1, [self::WARNING]], [$ledger->count(), array_column($this->logger->logged, 0)]);
        self::assertInstanceOf(LockReleasingException::class, $this->logger->logged[0][1]['exception'] ?? null);
    }

    public function testRepeatedTicksListASettledHeadOnlyOncePerListingInterval(): void
    {
        $this->open(RecordedForge::change('7', 'a', '2026-11-02T09:00:00Z'), RecordedForge::change('8', 'b', '2026-11-02T09:00:00Z'));
        $listed = [];
        $durations = self::createStub(MainCheckDurations::class);
        $durations->method('completedRunsOfChange')->willReturnCallback(static function (string $project, OpenChange $change) use (&$listed): array {
            $listed[] = $change->id->value;

            return [];
        });
        $checks = $this->checks($durations, new InMemoryLedger());

        for ($tick = 0; $tick <= 10; ++$tick) {
            $checks->recordNewOf($this->project());
            $this->clock->sleep(60);
        }

        self::assertSame(['7', '8', '7', '8'], $listed);
    }

    public function testATickJustBeforeTheListingIntervalEndsListsNothing(): void
    {
        $this->open(RecordedForge::change('7', 'a', '2026-11-02T09:00:00Z'));
        $checks = $this->checks($this->durationsOf(['7' => [new MainCiRun(52, 1)]]), new InMemoryLedger());
        $checks->recordNewOf($this->project());
        $this->clock->sleep(PullRequestChecks::LISTING_SECONDS - 1);
        $checks->recordNewOf($this->project());
        $before = $this->listings;
        $this->clock->sleep(1);

        $checks->recordNewOf($this->project());

        self::assertSame([1, 2], [$before, $this->listings]);
    }

    public function testRepeatedTicksWithAPoolThatRefusesWritesListNothingAndLogEachSkippedListing(): void
    {
        $this->open(RecordedForge::change('7', 'a', '2026-11-02T09:00:00Z'));
        $refusing = self::createStub(CacheItemPoolInterface::class);
        $refusing->method('getItem')->willReturnCallback(static fn (): CacheItem => new CacheItem());
        $refusing->method('save')->willReturn(false);
        $this->listingPool = $refusing;
        $checks = $this->checks($this->durationsOf(['7' => [new MainCiRun(52, 1)]]), $ledger = new InMemoryLedger());

        for ($tick = 0; $tick < 3; ++$tick) {
            $checks->recordNewOf($this->project());
            $this->clock->sleep(PullRequestChecks::LISTING_SECONDS);
        }

        self::assertSame([0, 0, array_fill(0, 3, self::NOT_SCHEDULED)], [$this->listings, $ledger->count(), array_column($this->logger->logged, 0)]);
    }

    public function testANewHeadIsListedOnItsFirstTick(): void
    {
        $this->open(RecordedForge::change('7', 'a', '2026-11-02T09:00:00Z'));
        $heads = [];
        $durations = self::createStub(MainCheckDurations::class);
        $durations->method('completedRunsOfChange')->willReturnCallback(static function (string $project, OpenChange $change) use (&$heads): array {
            $heads[] = $change->head->hash[0];

            return [];
        });
        $checks = $this->checks($durations, new InMemoryLedger());
        $checks->recordNewOf($this->project());
        $this->open(RecordedForge::change('7', 'b', '2026-11-02T09:05:00Z'));
        $this->clock->sleep(60);

        $checks->recordNewOf($this->project());

        self::assertSame(['a', 'b'], $heads);
    }

    public function testALockAnotherTickTookAfterItRanOutEndsTheTickWithoutASecondLine(): void
    {
        $change = RecordedForge::change('7', 'a', '2026-11-02T09:00:00Z');
        $this->open($change);
        $store = new ExpiringStore();
        $this->locks = new LockFactory($store);
        $ledger = new InMemoryLedger();
        $durations = self::createStub(MainCheckDurations::class);
        $durations->method('completedRunsOfChange')->willReturn([new MainCiRun(52, 1), new MainCiRun(51, 1)]);
        // Made outside the read, so the other tick still holds it when the read returns.
        $other = $this->locks->createLock('watcher-pull-request-checks-'.hash('sha256', 'alpha'));
        $durations->method('checkOf')->willReturnCallback(function (string $project, MainCiRun $run) use ($store, $ledger, $change, $other): MainCheckDuration {
            $this->reads[] = $run->id;
            $store->expire();
            self::assertTrue($other->acquire(false));
            new WatcherLedger($ledger)->pullRequestCheckMeasured(new PullRequestAttempt('alpha', $change, $run), null);

            return new MainCheckDuration(new DateTimeImmutable('2026-11-02T09:30:00+00:00'), 1200);
        });

        $this->checks($durations, $ledger)->recordNewOf($this->project());

        self::assertSame([[52], ['pull-request-check:5:alpha:1:7:52:1'], [self::WARNING]], [$this->reads, $ledger->subjects(), array_column($this->logger->logged, 0)]);
        self::assertInstanceOf(LockConflictedException::class, $this->logger->logged[0][1]['exception'] ?? null);
    }

    public function testALockThatRanOutWhileAnotherTickRecordedTheAttemptAndLeftIsTakenAgainWithoutASecondLine(): void
    {
        $change = RecordedForge::change('7', 'a', '2026-11-02T09:00:00Z');
        $this->open($change);
        $store = new ExpiringStore();
        $this->locks = new LockFactory($store);
        $ledger = new InMemoryLedger();
        $durations = self::createStub(MainCheckDurations::class);
        $durations->method('completedRunsOfChange')->willReturn([new MainCiRun(52, 1), new MainCiRun(51, 1)]);
        $durations->method('checkOf')->willReturnCallback(function (string $project, MainCiRun $run) use ($store, $ledger, $change): MainCheckDuration {
            $this->reads[] = $run->id;

            if (52 === $run->id) {
                $store->expire();
                $other = $this->locks->createLock('watcher-pull-request-checks-'.hash('sha256', 'alpha'));
                self::assertTrue($other->acquire(false));
                new WatcherLedger($ledger)->pullRequestCheckMeasured(new PullRequestAttempt('alpha', $change, $run), null);
                $other->release();
            }

            return new MainCheckDuration(new DateTimeImmutable('2026-11-02T09:30:00+00:00'), 1200);
        });

        $this->checks($durations, $ledger)->recordNewOf($this->project());

        self::assertSame([[52, 51], ['pull-request-check:5:alpha:1:7:52:1', 'pull-request-check:5:alpha:1:7:51:1'], []], [$this->reads, $ledger->subjects(), $this->logger->logged]);
    }

    public function testALockAnotherTickTookDuringAListingWithoutNewRunsEndsTheTickBeforeTheNextHeadsSlotIsTaken(): void
    {
        $this->open(RecordedForge::change('7', 'a', '2026-11-02T09:00:00Z'), RecordedForge::change('8', 'b', '2026-11-02T09:00:00Z'));
        $store = new ExpiringStore();
        $this->locks = new LockFactory($store);
        $listed = [];
        // Made outside the listing, so the other tick still holds it when the listing returns.
        $other = $this->locks->createLock('watcher-pull-request-checks-'.hash('sha256', 'alpha'));
        $durations = self::createStub(MainCheckDurations::class);
        $durations->method('completedRunsOfChange')->willReturnCallback(static function (string $project, OpenChange $change) use (&$listed, $store, $other): array {
            $listed[] = $change->id->value;

            if (1 === count($listed)) {
                $store->expire();
                self::assertTrue($other->acquire(false));
            }

            return [];
        });
        $checks = $this->checks($durations, new InMemoryLedger());

        $checks->recordNewOf($this->project());
        $before = $listed;
        $other->release();
        $checks->recordNewOf($this->project());

        self::assertSame([['7'], ['7', '8'], [self::WARNING]], [$before, $listed, array_column($this->logger->logged, 0)]);
        self::assertInstanceOf(LockConflictedException::class, $this->logger->logged[0][1]['exception'] ?? null);
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-11-02 10:00:00 UTC');
        $this->listingPool = new ArrayAdapter();
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        $this->entities = $entities;
        EmptyDatabase::rowsIn(self::getContainer());
        $this->locks = new LockFactory(new InMemoryStore());
        $this->logger = new RecordingLogger();
    }

    private function open(OpenChange ...$changes): void
    {
        new SeenListings($this->entities, new LockFactory(new InMemoryStore()))->record('alpha', array_values($changes), null);
    }

    /**
     * @param array<array-key, list<MainCiRun>> $runsByChange
     */
    private function durationsOf(array $runsByChange): MainCheckDurations
    {
        $durations = self::createStub(MainCheckDurations::class);
        $durations->method('completedRunsOfChange')->willReturnCallback(function (string $project, OpenChange $change) use ($runsByChange): array {
            ++$this->listings;

            return $runsByChange[$change->id->value] ?? [];
        });
        $durations->method('checkOf')->willReturnCallback(function (string $project, MainCiRun $run): MainCheckDuration {
            $this->reads[] = $run->id;

            return new MainCheckDuration(new DateTimeImmutable('2026-11-02T09:30:00+00:00'), 1200);
        });

        return $durations;
    }

    private function checks(MainCheckDurations $durations, InMemoryLedger $ledger): PullRequestChecks
    {
        $find = new FindChangedPullRequests(new RecordedForge(), new SeenListings($this->entities, new LockFactory(new InMemoryStore())), $this->logger);

        return new PullRequestChecks($durations, $find, new WatcherLedger($ledger), $this->locks, $this->listingPool, $this->clock, $this->logger, new SlowPullRequestChecks(new SlowCheckIssue(self::createStub(MainCheckAlerts::class), new SlowCheckLedger($ledger), $this->locks, $this->logger), new SlowCheckDetails(self::createStub(CheckTestReports::class), $this->logger), new SlowCheckLedger($ledger), $this->logger));
    }

    private function project(): WatchedProject
    {
        return new WatchedProject('alpha', new ChangeSource('repo', 'main'), 'Review it.', self::createStub(ChangeTexts::class), self::createStub(AuthorTrust::class));
    }
}
