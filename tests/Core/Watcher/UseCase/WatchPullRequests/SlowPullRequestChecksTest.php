<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\FindChangedPullRequests;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\SeenListings;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\MainChecks;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\MeasuredHead;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\PullRequestAttempt;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\PullRequestChecks;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowCheckDetails;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowCheckIssue;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowCheckLedger;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowMainChecks;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowPullRequestChecks;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchedProject;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherEventNotRecorded;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\AuthorTrust;
use Intakt\Plugin\Forge\Contract\ChangeTexts;
use Intakt\Plugin\Forge\Contract\CheckTestReport;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\GatesTestPass;
use Intakt\Plugin\Forge\Contract\MainCheckAlert;
use Intakt\Plugin\Forge\Contract\MainCheckDuration;
use Intakt\Plugin\Forge\Contract\MainCheckDurations;
use Intakt\Plugin\Forge\Contract\MainCiRun;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\SlowTestFile;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordedForge;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordingLogger;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\Stub;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[Group('persistence')]
#[CoversClass(SlowPullRequestChecks::class)]
#[CoversClass(SlowHeads::class)]
#[CoversClass(MeasuredHead::class)]
#[UsesClass(PullRequestChecks::class)]
#[UsesClass(PullRequestAttempt::class)]
#[UsesClass(SlowCheckDetails::class)]
#[UsesClass(CheckTestReport::class)]
#[UsesClass(SlowTestFile::class)]
#[UsesClass(SlowCheckIssue::class)]
#[UsesClass(SlowCheckLedger::class)]
#[UsesClass(MainChecks::class)]
#[UsesClass(SlowMainChecks::class)]
#[UsesClass(WatcherLedger::class)]
#[UsesClass(WatchedProject::class)]
#[UsesClass(ChangeSource::class)]
#[UsesClass(MainCiRun::class)]
#[UsesClass(MainCheckDuration::class)]
#[UsesClass(MainCheckAlert::class)]
#[UsesClass(WatcherEventNotRecorded::class)]
#[UsesClass(FindChangedPullRequests::class)]
#[UsesClass(SeenListings::class)]
#[UsesClass(OpenChange::class)]
final class SlowPullRequestChecksTest extends KernelTestCase
{
    private const string WARNING = 'The slow checks of a pull request of {project} are reported on a later tick, because their issue could not be filed, updated or recorded.';

    private EntityManagerInterface $entities;

    private LockFactory $locks;

    private RecordingLogger $logger;

    private PublishedMainCheckAlerts $alerts;

    private RecordedCheckTestReports $reports;

    private InMemoryLedger $ledger;

    private MockClock $clock;

    private ArrayAdapter $listingPool;

    /** @var array<int, ?int> */
    private array $checkSecondsByRun = [];

    /** @var array<string, list<MainCiRun>> */
    private array $runsByHead = [];

    private bool $rateLimited = false;

    private string $change = '7';

    public function testASecondConsecutiveHeadOfSeventeenMinutesAndOneSecondFilesAnIssueNamingBothHeadsAndTheTestsOfTheNewerOne(): void
    {
        $this->reports->byRun[62] = new CheckTestReport([new SlowTestFile('tests/Gates/GateTest.php', 45.722), new SlowTestFile('tests/Core/ATest.php', 12.04)], GatesTestPass::Ran);
        $this->measured('a', new MainCiRun(61, 1), 1080);
        $this->measured('b', new MainCiRun(62, 2), 1021);

        self::assertEquals([new MainCheckAlert(
            'CI: the check on a pull request runs over 17 minutes',
            "The `check` job took over the 17-minute warning on two consecutive heads of pull request 7:\n\n- `".str_repeat('b', 40)."` took 17m 01s in CI run 62 (attempt 2). It finished at 2026-11-02T09:30:00+00:00.\n- `".str_repeat('a', 40)."` before it took 18m 00s in CI run 61 (attempt 1). It finished at 2026-11-02T09:30:00+00:00.\n\nThe slowest test files of CI run 62 (attempt 2):\n\n- `tests/Gates/GateTest.php`: 45.7 seconds\n- `tests/Core/ATest.php`: 12.0 seconds\n\nThe gates test pass ran.\n\nIntakt updates this issue while it is open, each time a check on `main` or on two consecutive heads of a pull request takes over 17 minutes. Close it once the check is fast again; a later slow check then files a new one.",
        )], $this->alerts->published);
    }

    #[DataProvider('durationsWithinTheWarning')]
    public function testASecondConsecutiveHeadWithinTheWarningFilesNothing(int $seconds): void
    {
        $this->measured('a', new MainCiRun(61, 1), 1080);
        $this->measured('b', new MainCiRun(62, 1), $seconds);

        self::assertSame([], $this->alerts->published);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function durationsWithinTheWarning(): iterable
    {
        yield '16m59s' => [1019];
        yield 'exactly 17m00s' => [1020];
    }

    #[DataProvider('durationsWithinTheWarning')]
    public function testASlowHeadAfterAHeadWithinTheWarningFilesNothing(int $seconds): void
    {
        $this->measured('a', new MainCiRun(61, 1), $seconds);
        $this->measured('b', new MainCiRun(62, 1), 1500);

        self::assertSame([], $this->alerts->published);
    }

    public function testOneSlowHeadAloneFilesNothing(): void
    {
        $this->measured('a', new MainCiRun(61, 1), 1500);

        self::assertSame([[], []], [$this->alerts->published, $this->reports->asked]);
    }

    public function testRepeatedSlowAttemptsAndRunsOfOneHeadFileNothing(): void
    {
        $this->measured('a', new MainCiRun(61, 1), 1500);
        $this->measured('a', new MainCiRun(61, 2), 1500);
        $this->measured('a', new MainCiRun(62, 1), 1500);

        self::assertSame([], $this->alerts->published);
    }

    public function testSlowHeadsOfTwoDifferentPullRequestsFileNothing(): void
    {
        $this->measured('a', new MainCiRun(61, 1), 1500);
        $this->change = '8';
        $this->measured('b', new MainCiRun(62, 1), 1500);

        self::assertSame([], $this->alerts->published);
    }

    public function testAShorterCheckOnTheHeadBetweenTwoSlowHeadsFilesNothing(): void
    {
        $this->measured('a', new MainCiRun(61, 1), 1500);
        $this->measured('b', new MainCiRun(62, 1), 600);
        $this->measured('c', new MainCiRun(63, 1), 1500);

        self::assertSame([], $this->alerts->published);
    }

    public function testAShorterRerunOfTheFirstHeadInterruptsTheSequence(): void
    {
        $this->measured('a', new MainCiRun(61, 1), 1500);
        $this->measured('a', new MainCiRun(61, 2), 600);
        $this->measured('b', new MainCiRun(62, 1), 1500);

        self::assertSame([], $this->alerts->published);
    }

    // Forced in the order a forge lists them, newest first, so the older slow run is measured after the fast one that settled the head.
    public function testAnOlderSlowRunOfAHeadWhoseNewestRunIsShorterFilesNothing(): void
    {
        $this->measured('a', new MainCiRun(61, 1), 1500);
        $this->checkSecondsByRun = [63 => 600, 62 => 1500];
        $this->runsByHead['b'] = [new MainCiRun(63, 1), new MainCiRun(62, 1)];

        $this->tick('7', 'b');

        self::assertSame([], $this->alerts->published);
    }

    public function testASlowRerunOfTheSecondHeadFilesTheIssue(): void
    {
        $this->measured('a', new MainCiRun(61, 1), 1500);
        $this->measured('b', new MainCiRun(62, 1), 600);
        $this->measured('b', new MainCiRun(62, 2), 1500);

        self::assertCount(1, $this->alerts->published);
        self::assertStringContainsString('CI run 62 (attempt 2)', $this->alerts->published[0]->body);
    }

    public function testAHeadWithoutACheckJobNeitherCountsNorInterruptsTheSequence(): void
    {
        $this->measured('a', new MainCiRun(61, 1), 1500);
        $this->measured('b', new MainCiRun(62, 1), null);
        $before = count($this->alerts->published);
        $this->measured('c', new MainCiRun(63, 1), 1500);

        self::assertSame([0, 1], [$before, count($this->alerts->published)]);
    }

    public function testAThirdConsecutiveSlowHeadUpdatesTheRecordedIssueWithItsOwnTests(): void
    {
        $this->reports->byRun[63] = new CheckTestReport([new SlowTestFile('tests/Core/BTest.php', 90.0)], GatesTestPass::Skipped);
        $this->measured('a', new MainCiRun(61, 1), 1500);
        $this->measured('b', new MainCiRun(62, 1), 1500);
        $this->measured('c', new MainCiRun(63, 1), 1080);

        self::assertSame([null, 7], $this->alerts->recorded);
        self::assertStringContainsString('`'.str_repeat('c', 40).'` took 18m 00s in CI run 63', $this->alerts->published[1]->body);
        self::assertStringContainsString('`'.str_repeat('b', 40).'` before it took 25m 00s in CI run 62', $this->alerts->published[1]->body);
        self::assertStringContainsString("The slowest test files of CI run 63 (attempt 1):\n\n- `tests/Core/BTest.php`: 90.0 seconds\n\nThe gates test pass was skipped.", $this->alerts->published[1]->body);
    }

    public function testAReportedPairIsNotPublishedAgainOnTheNextTicks(): void
    {
        $this->measured('a', new MainCiRun(61, 1), 1500);
        $this->measured('b', new MainCiRun(62, 1), 1500);
        $this->tick('7', 'b');
        $this->clock->sleep(PullRequestChecks::LISTING_SECONDS);
        $this->tick('7', 'b');

        self::assertCount(1, $this->alerts->published);
    }

    // The slow line stands before the measured one, so a stop between the two loses no alert.
    public function testThePairAndItsReportAreRecordedUnderTheProject(): void
    {
        $this->measured('a', new MainCiRun(61, 1), 1500);
        $this->measured('b', new MainCiRun(62, 1), 1021);

        self::assertSame([LedgerEventKind::PullRequestCheckMeasured, LedgerEventKind::SlowPullRequestCheckMeasured, LedgerEventKind::PullRequestCheckMeasured, LedgerEventKind::SlowPullRequestCheckReported], $this->ledger->kinds());
        self::assertSame(['slow-pull-request-check:alpha', 'slow-pull-request-check:alpha'], [$this->ledger->subjects()[1], $this->ledger->subjects()[3]]);
        self::assertSame(['project' => 'alpha', 'change' => '7', 'head' => str_repeat('b', 40), 'run' => 62, 'attempt' => 1, 'completed_at' => '2026-11-02T09:30:00+00:00', 'seconds' => 1021, 'previous' => ['head' => str_repeat('a', 40), 'run' => 61, 'attempt' => 1, 'completed_at' => '2026-11-02T09:30:00+00:00', 'seconds' => 1500]], $this->ledger->payloads()[1]);
        self::assertSame(['project' => 'alpha', 'change' => '7', 'head' => str_repeat('b', 40), 'run' => 62, 'attempt' => 1, 'issue' => 7], $this->ledger->payloads()[3]);
    }

    public function testAFailedPublicationIsLoggedAndTriedAgainOnATickThatListsNothing(): void
    {
        $this->measured('a', new MainCiRun(61, 1), 1500);
        $this->alerts->failure = new ForgeWriteFailed('GitHub answered 502 to a write.');
        $this->measured('b', new MainCiRun(62, 1), 1500);
        $this->alerts->failure = null;

        $this->tick('7', 'b');

        self::assertSame([1, [self::WARNING]], [count($this->alerts->published), array_column($this->logger->logged, 0)]);
    }

    #[DataProvider('headsOfThePair')]
    public function testAPairWhoseRerunFinishedWithinTheWarningBeforeItsPublicationFilesNothing(string $head, int $run): void
    {
        $this->measured('a', new MainCiRun(61, 1), 1080);
        $this->alerts->failure = new ForgeWriteFailed('GitHub answered 502 to a write.');
        $this->measured('b', new MainCiRun(62, 1), 1080);
        $this->alerts->failure = null;

        $this->measured($head, new MainCiRun($run, 2), 600);
        $this->tick('7', 'b');

        self::assertSame([], $this->alerts->published);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function headsOfThePair(): iterable
    {
        yield 'the second head' => ['b', 62];
        yield 'the first head' => ['a', 61];
    }

    public function testAFailedPublicationIsTriedAgainWhileTheListingsAreRateLimited(): void
    {
        $this->measured('a', new MainCiRun(61, 1), 1500);
        $this->alerts->failure = new ForgeWriteFailed('GitHub answered 502 to a write.');
        $this->measured('b', new MainCiRun(62, 1), 1500);
        $this->alerts->failure = null;
        $this->rateLimited = true;

        $this->tick('7', 'c');

        self::assertCount(1, $this->alerts->published);
    }

    public function testAPullRequestAndMainUpdateTheIssueTheOtherOneFiledWithoutRepeatingEachOther(): void
    {
        $this->mainMeasured(new MainCiRun(31, 1));
        $this->measured('a', new MainCiRun(61, 1), 1500);
        $this->measured('b', new MainCiRun(62, 1), 1500);
        $this->mainMeasured(new MainCiRun(31, 1));
        $this->tick('7', 'b');
        $this->mainMeasured(new MainCiRun(32, 1));
        $this->tick('7', 'b');

        self::assertSame([null, 7, 7], $this->alerts->recorded);
        self::assertSame(
            ['CI: the check on main runs over 17 minutes', 'CI: the check on a pull request runs over 17 minutes', 'CI: the check on main runs over 17 minutes'],
            array_map(static fn (MainCheckAlert $alert): string => $alert->title, $this->alerts->published),
        );
    }

    // Forced in the order that would file twice without the shared lock: the pull request's report starts while main's is being filed.
    public function testAPullRequestReportThatStartsWhileMainIsPublishingWaitsAndUpdatesMainsIssue(): void
    {
        $this->measured('a', new MainCiRun(61, 1), 1500);
        $overlaps = 0;
        $this->alerts->whilePublishing = function () use (&$overlaps): void {
            if (0 === $overlaps++) {
                $this->measured('b', new MainCiRun(62, 1), 1500);
            }
        };

        $this->mainMeasured(new MainCiRun(31, 1));
        $afterTheOverlap = $this->alerts->recorded;
        $this->tick('7', 'b');

        self::assertSame([[null], [null, 7], []], [$afterTheOverlap, $this->alerts->recorded, $this->logger->logged]);
    }

    // Forced in the order that would publish twice: another tick takes the lock that ran out during the job read.
    public function testATickThatLostItsLockLeavesTheReportToTheOtherTick(): void
    {
        $this->measured('a', new MainCiRun(61, 1), 1500);
        $this->alerts->failure = new ForgeWriteFailed('GitHub answered 502 to a write.');
        $this->measured('b', new MainCiRun(62, 1), 1500);
        $this->alerts->failure = null;
        $store = new ExpiringStore();
        $this->locks = new LockFactory($store);
        $other = $this->locks->createLock('watcher-pull-request-checks-'.hash('sha256', 'alpha'));
        $durations = self::createStub(MainCheckDurations::class);
        $durations->method('completedRunsOfChange')->willReturnCallback(static function () use ($store, $other): array {
            $store->expire();
            self::assertTrue($other->acquire(false));

            return [];
        });
        $this->clock->sleep(PullRequestChecks::LISTING_SECONDS);

        $this->checks($durations)->recordNewOf($this->project());

        self::assertSame([], $this->alerts->published);
    }

    public function testALockOfTheIssueThatCannotBeTriedIsLoggedInsteadOfFailingTheTick(): void
    {
        $ledger = new SlowCheckLedger($this->ledger);
        $check = new MainCheckDuration(new DateTimeImmutable('2026-11-02T09:30:00+00:00'), 1500);
        $ledger->slowPullRequestCheckMeasured('alpha', new SlowHeads('7', new MeasuredHead('b', new MainCiRun(62, 1), $check), new MeasuredHead('a', new MainCiRun(61, 1), $check)));

        new SlowPullRequestChecks(new SlowCheckIssue($this->alerts, $ledger, new LockFactory(new UnreachableStore()), $this->logger), new SlowCheckDetails($this->reports, $this->logger), $ledger, $this->logger)->reportNewest($this->project());

        self::assertSame([[], [self::WARNING]], [$this->alerts->published, array_column($this->logger->logged, 0)]);
    }

    protected function setUp(): void
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        $this->entities = $entities;
        EmptyDatabase::rowsIn(self::getContainer());
        $this->locks = new LockFactory(new InMemoryStore());
        $this->logger = new RecordingLogger();
        $this->alerts = new PublishedMainCheckAlerts();
        $this->reports = new RecordedCheckTestReports();
        $this->ledger = new InMemoryLedger();
        $this->clock = new MockClock('2026-11-02 10:00:00 UTC');
        $this->listingPool = new ArrayAdapter();
    }

    // Past the listing interval first, because a rerun of a head already listed is seen only then.
    private function measured(string $head, MainCiRun $run, ?int $seconds): void
    {
        $this->checkSecondsByRun[$run->id] = $seconds;
        $this->runsByHead[$head] = [$run];
        $this->clock->sleep(PullRequestChecks::LISTING_SECONDS);
        $this->tick($this->change, $head);
    }

    private function tick(string $change, string $head): void
    {
        new SeenListings($this->entities, new LockFactory(new InMemoryStore()))->record('alpha', [RecordedForge::change($change, $head, '2026-11-02T09:00:00Z')], null);

        $this->checks($this->durations())->recordNewOf($this->project());
    }

    private function mainMeasured(MainCiRun $run): void
    {
        $this->checkSecondsByRun[$run->id] = 1500;
        $slowChecks = new SlowCheckLedger($this->ledger);
        $durations = $this->durations();
        $durations->method('completedRunsOn')->willReturn([$run]);

        new MainChecks($durations, new WatcherLedger($this->ledger), $this->locks, $this->logger, new SlowMainChecks($this->issue($slowChecks), new SlowCheckDetails($this->reports, $this->logger), $slowChecks, $this->logger))->recordNewOf($this->project());
    }

    private function durations(): MainCheckDurations&Stub
    {
        $durations = self::createStub(MainCheckDurations::class);
        $durations->method('completedRunsOfChange')->willReturnCallback(fn (string $project, OpenChange $change): array => $this->rateLimited ? throw new ForgeRateLimited(new DateTimeImmutable('2026-11-02T11:00:00+00:00')) : $this->runsByHead[$change->head->hash[0]] ?? []);
        $durations->method('checkOf')->willReturnCallback(function (string $project, MainCiRun $run): ?MainCheckDuration {
            $seconds = $this->checkSecondsByRun[$run->id] ?? null;

            return null === $seconds ? null : new MainCheckDuration(new DateTimeImmutable('2026-11-02T09:30:00+00:00'), $seconds);
        });

        return $durations;
    }

    private function checks(MainCheckDurations $durations): PullRequestChecks
    {
        $slowChecks = new SlowCheckLedger($this->ledger);
        $find = new FindChangedPullRequests(new RecordedForge(), new SeenListings($this->entities, new LockFactory(new InMemoryStore())), $this->logger);

        return new PullRequestChecks($durations, $find, new WatcherLedger($this->ledger), $this->locks, $this->listingPool, $this->clock, $this->logger, new SlowPullRequestChecks($this->issue($slowChecks), new SlowCheckDetails($this->reports, $this->logger), $slowChecks, $this->logger));
    }

    private function issue(SlowCheckLedger $ledger): SlowCheckIssue
    {
        return new SlowCheckIssue($this->alerts, $ledger, $this->locks, $this->logger);
    }

    private function project(): WatchedProject
    {
        return new WatchedProject('alpha', new ChangeSource('repo', 'main'), 'Review it.', self::createStub(ChangeTexts::class), self::createStub(AuthorTrust::class));
    }
}
