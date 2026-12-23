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
use Intakt\Plugin\Forge\Contract\CheckTestReport;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\GatesTestPass;
use Intakt\Plugin\Forge\Contract\MainCheckAlert;
use Intakt\Plugin\Forge\Contract\MainCheckDuration;
use Intakt\Plugin\Forge\Contract\MainCheckDurations;
use Intakt\Plugin\Forge\Contract\MainCiRun;
use Intakt\Plugin\Forge\Contract\SlowTestFile;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordingLogger;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[CoversClass(SlowMainChecks::class)]
#[UsesClass(MainChecks::class)]
#[UsesClass(WatcherLedger::class)]
#[UsesClass(SlowCheckDetails::class)]
#[UsesClass(CheckTestReport::class)]
#[UsesClass(SlowTestFile::class)]
#[UsesClass(SlowCheckIssue::class)]
#[UsesClass(SlowCheckLedger::class)]
#[UsesClass(WatchedProject::class)]
#[UsesClass(ChangeSource::class)]
#[UsesClass(MainCiRun::class)]
#[UsesClass(MainCheckDuration::class)]
#[UsesClass(MainCheckAlert::class)]
#[UsesClass(WatcherEventNotRecorded::class)]
final class SlowMainChecksTest extends TestCase
{
    private const string WARNING = 'The slow check of the main branch of {project} is reported on a later tick, because its issue could not be filed, updated or recorded.';

    private LockFactory $locks;

    private RecordingLogger $logger;

    private PublishedMainCheckAlerts $alerts;

    private RecordedCheckTestReports $reports;

    private InMemoryLedger $ledger;

    /** @var array<int, ?int> */
    private array $checkSecondsByRun = [];

    /** @var list<int> */
    private array $reads = [];

    private ForgeReadFailed|ForgeRateLimited|null $listingFailure = null;

    public function testAMainCheckOfSeventeenMinutesAndOneSecondFilesAnIssueNamingItsRunDurationSlowestTestFilesAndGatesPass(): void
    {
        $this->checkSecondsByRun = [31 => 1021];
        $this->reports->byRun[31] = new CheckTestReport([new SlowTestFile('tests/Gates/GateTest.php', 45.722), new SlowTestFile('tests/Core/ATest.php', 12.04)], GatesTestPass::Ran);

        $this->tick(new MainCiRun(31, 2));

        self::assertEquals([new MainCheckAlert(
            'CI: the check on main runs over 17 minutes',
            "The `check` job of CI run 31 (attempt 2) on `main` took 17m 01s, over the 17-minute warning. It finished at 2026-11-02T09:30:00+00:00.\n\nThe slowest test files of CI run 31 (attempt 2):\n\n- `tests/Gates/GateTest.php`: 45.7 seconds\n- `tests/Core/ATest.php`: 12.0 seconds\n\nThe gates test pass ran.\n\nIntakt updates this issue while it is open, each time a newer run on `main` takes over 17 minutes. Close it once the check is fast again; a later slow run then files a new one.",
        )], $this->alerts->published);
    }

    public function testAMainCheckOfSixteenMinutesAndFiftyNineSecondsFilesNothingAndReadsNoLog(): void
    {
        $this->checkSecondsByRun = [31 => 1019];

        $this->tick(new MainCiRun(31, 1));

        self::assertSame([[], [], ['main-check:5:alpha:31:1']], [$this->alerts->published, $this->reports->asked, $this->ledger->subjects()]);
    }

    public function testAMainCheckOfExactlySeventeenMinutesFilesNothing(): void
    {
        $this->checkSecondsByRun = [31 => 1020];

        $this->tick(new MainCiRun(31, 1));

        self::assertSame([], $this->alerts->published);
    }

    public function testAnAttemptThatRanNoCheckJobFilesNothing(): void
    {
        $this->checkSecondsByRun = [31 => null];

        $this->tick(new MainCiRun(31, 1));

        self::assertSame([], $this->alerts->published);
    }

    public function testThePublishedReportIsRecordedWithTheIssueNumberUnderTheProjectsSubject(): void
    {
        $this->checkSecondsByRun = [31 => 1021];

        $this->tick(new MainCiRun(31, 1));

        self::assertSame(['slow-main-check:alpha', 'main-check:5:alpha:31:1', 'slow-main-check:alpha'], $this->ledger->subjects());
        self::assertSame(['project' => 'alpha', 'run' => 31, 'attempt' => 1, 'issue' => 7], $this->ledger->payloads()[2]);
    }

    public function testAFailedPublicationIsTriedAgainAfterTheListingDroppedItsAttempt(): void
    {
        $this->checkSecondsByRun = [31 => 1021, 41 => 600];
        $this->alerts->failure = new ForgeWriteFailed('GitHub answered 502 to a write.');

        $this->tick(new MainCiRun(31, 1));
        $this->alerts->failure = null;
        $this->tick(new MainCiRun(41, 1));

        self::assertCount(1, $this->alerts->published);
        self::assertStringContainsString('CI run 31 (attempt 1)', $this->alerts->published[0]->body);
    }

    #[DataProvider('failedListings')]
    public function testAFailedPublicationIsTriedAgainWhileTheListingFails(ForgeReadFailed|ForgeRateLimited $listingFailure): void
    {
        $this->checkSecondsByRun = [31 => 1021];
        $this->alerts->failure = new ForgeWriteFailed('GitHub answered 502 to a write.');
        $this->tick(new MainCiRun(31, 1));
        $this->alerts->failure = null;
        $this->listingFailure = $listingFailure;

        $this->tick(new MainCiRun(31, 1));

        self::assertCount(1, $this->alerts->published);
    }

    /**
     * @return iterable<string, array{ForgeReadFailed|ForgeRateLimited}>
     */
    public static function failedListings(): iterable
    {
        yield 'a failed read' => [new ForgeReadFailed('GitHub answered 500 to a read.')];
        yield 'a rate limit' => [new ForgeRateLimited(new DateTimeImmutable('2026-11-02T10:00:00+00:00'))];
    }

    public function testASlowAttemptOlderThanTheNewestSlowOneNeverReplacesItsText(): void
    {
        $this->checkSecondsByRun = [32 => 1080, 31 => 1500];

        $this->tick(new MainCiRun(32, 1));
        $this->tick(new MainCiRun(32, 1), new MainCiRun(31, 1));

        self::assertCount(1, $this->alerts->published);
    }

    public function testASlowRerunOfTheNewestSlowRunIsReported(): void
    {
        $this->checkSecondsByRun = [31 => 1500];

        $this->tick(new MainCiRun(31, 1));
        $this->tick(new MainCiRun(31, 2));

        self::assertCount(2, $this->alerts->published);
    }

    public function testASlowAttemptIsReportedOnceOverTwoTicks(): void
    {
        $this->checkSecondsByRun = [31 => 1500];

        $this->tick(new MainCiRun(31, 1));
        $this->tick(new MainCiRun(31, 1));

        self::assertCount(1, $this->alerts->published);
    }

    public function testANewerSlowRunOnMainIsReportedAgainWithItsOwnRunAndDuration(): void
    {
        $this->checkSecondsByRun = [31 => 1500, 32 => 1080];

        $this->tick(new MainCiRun(31, 1));
        $this->tick(new MainCiRun(32, 1), new MainCiRun(31, 1));

        self::assertCount(2, $this->alerts->published);
        self::assertStringStartsWith('The `check` job of CI run 32 (attempt 1) on `main` took 18m 00s,', $this->alerts->published[1]->body);
    }

    public function testTheUpdateNamesTheSlowestTestFilesAndTheGatesPassOfTheNewerRunOnly(): void
    {
        $this->checkSecondsByRun = [31 => 1500, 32 => 1080];
        $this->reports->byRun[31] = new CheckTestReport([new SlowTestFile('tests/Gates/GateTest.php', 45.7)], GatesTestPass::Ran);
        $this->reports->byRun[32] = new CheckTestReport([new SlowTestFile('tests/Core/ATest.php', 60.0)], GatesTestPass::Skipped);

        $this->tick(new MainCiRun(31, 1));
        $this->tick(new MainCiRun(32, 1));

        self::assertSame([null, 7], $this->alerts->recorded);
        self::assertStringContainsString("The slowest test files of CI run 32 (attempt 1):\n\n- `tests/Core/ATest.php`: 60.0 seconds\n\nThe gates test pass was skipped.", $this->alerts->published[1]->body);
        self::assertStringNotContainsString('GateTest.php', $this->alerts->published[1]->body);
    }

    public function testALogThatCannotBeReadStillFilesTheIssueWhichSaysThatTheTestsAreNotKnown(): void
    {
        $this->checkSecondsByRun = [31 => 1021];
        $this->reports->failure = new ForgeReadFailed('The job log download answered 410.');

        $this->tick(new MainCiRun(31, 1));

        self::assertCount(1, $this->alerts->published);
        self::assertStringContainsString('The slowest test files of CI run 31 (attempt 1), and whether its gates test pass ran, are not known', $this->alerts->published[0]->body);
    }

    public function testARateLimitedLogLeavesTheReportToTheNextTick(): void
    {
        $this->checkSecondsByRun = [31 => 1021];
        $this->reports->failure = new ForgeRateLimited(new DateTimeImmutable('2026-11-02T10:00:00+00:00'));

        $this->tick(new MainCiRun(31, 1));
        $limited = $this->alerts->published;
        $this->reports->failure = null;
        $this->tick(new MainCiRun(31, 1));

        self::assertSame([[], 1, [self::WARNING]], [$limited, count($this->alerts->published), array_column($this->logger->logged, 0)]);
    }

    public function testAReportedAttemptCostsNoSecondLog(): void
    {
        $this->checkSecondsByRun = [31 => 1021];

        $this->tick(new MainCiRun(31, 1));
        $this->tick(new MainCiRun(31, 1));

        self::assertCount(1, $this->reports->asked);
    }

    public function testTheNextReportNamesTheIssueTheLastOneFiledOrUpdated(): void
    {
        $this->checkSecondsByRun = [31 => 1500, 32 => 1080];

        $this->tick(new MainCiRun(31, 1));
        $this->tick(new MainCiRun(32, 1));

        self::assertSame([null, 7], $this->alerts->recorded);
    }

    public function testOnlyTheNewestSlowAttemptOfTheListingIsReported(): void
    {
        $this->checkSecondsByRun = [33 => 600, 32 => 1080, 31 => 1500];

        $this->tick(new MainCiRun(33, 1), new MainCiRun(32, 1), new MainCiRun(31, 1));

        self::assertCount(1, $this->alerts->published);
        self::assertStringContainsString('CI run 32 (attempt 1)', $this->alerts->published[0]->body);
    }

    public function testTheWarningNamesTheProjectsBaseBranch(): void
    {
        $this->checkSecondsByRun = [31 => 1021];

        $this->tickOn('trunk', new MainCiRun(31, 1));

        self::assertSame('CI: the check on trunk runs over 17 minutes', $this->alerts->published[0]->title);
    }

    public function testAFailedPublicationIsLoggedAndTriedAgainOnTheNextTickWithoutMeasuringTheAttemptAgain(): void
    {
        $this->checkSecondsByRun = [31 => 1021];
        $this->alerts->failure = new ForgeWriteFailed('GitHub answered 502 to a write.');

        $this->tick(new MainCiRun(31, 1));
        $this->alerts->failure = null;
        $this->tick(new MainCiRun(31, 1));

        self::assertSame([[31], 1, [self::WARNING]], [$this->reads, count($this->alerts->published), array_column($this->logger->logged, 0)]);
    }

    public function testAReportTheLedgerRefusesIsLoggedAndPublishedAgainOnTheNextTick(): void
    {
        $this->ledger = new InMemoryLedger(2);
        $this->checkSecondsByRun = [31 => 1021];

        $this->tick(new MainCiRun(31, 1));
        $this->tick(new MainCiRun(31, 1));

        self::assertSame([2, [self::WARNING, self::WARNING]], [count($this->alerts->published), array_column($this->logger->logged, 0)]);
    }

    // Forced in the order that would file twice without the lock: the second tick runs while the first is publishing.
    public function testATickThatOverlapsAPublicationPublishesNothing(): void
    {
        $this->checkSecondsByRun = [31 => 1021];
        $overlapped = false;
        $this->alerts->whilePublishing = function () use (&$overlapped): void {
            if (!$overlapped) {
                $overlapped = true;
                $this->tick(new MainCiRun(31, 1));
            }
        };

        $this->tick(new MainCiRun(31, 1));

        self::assertSame([true, 1], [$overlapped, count($this->alerts->published)]);
    }

    protected function setUp(): void
    {
        $this->locks = new LockFactory(new InMemoryStore());
        $this->logger = new RecordingLogger();
        $this->alerts = new PublishedMainCheckAlerts();
        $this->reports = new RecordedCheckTestReports();
        $this->ledger = new InMemoryLedger();
    }

    private function tick(MainCiRun $newest, MainCiRun ...$older): void
    {
        $this->tickOn('main', $newest, ...$older);
    }

    private function tickOn(string $base, MainCiRun ...$runs): void
    {
        $durations = self::createStub(MainCheckDurations::class);
        $durations->method('completedRunsOn')->willReturnCallback(fn (): array => null === $this->listingFailure ? array_values($runs) : throw $this->listingFailure);
        $durations->method('checkOf')->willReturnCallback(function (string $project, MainCiRun $run): ?MainCheckDuration {
            $this->reads[] = $run->id;
            $seconds = $this->checkSecondsByRun[$run->id] ?? null;

            return null === $seconds ? null : new MainCheckDuration(new DateTimeImmutable('2026-11-02T09:30:00+00:00'), $seconds);
        });
        $slowChecks = new SlowCheckLedger($this->ledger);
        $project = new WatchedProject('alpha', new ChangeSource('repo', $base), 'Review it.', self::createStub(ChangeTexts::class), self::createStub(AuthorTrust::class));

        new MainChecks($durations, new WatcherLedger($this->ledger), $this->locks, $this->logger, new SlowMainChecks(new SlowCheckIssue($this->alerts, $slowChecks, $this->locks, $this->logger), new SlowCheckDetails($this->reports, $this->logger), $slowChecks, $this->logger))->recordNewOf($project);
    }
}
