<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Budget\Infrastructure\ConfiguredPrices;
use Intakt\Core\Budget\Infrastructure\DoctrineHolds;
use Intakt\Core\Budget\Infrastructure\DoctrineInstallWideFailures;
use Intakt\Core\Build\Contract\ReworkHolds;
use Intakt\Core\Dashboard\Domain\BoardColumn;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviewPages;
use Intakt\Core\Git\Contract\BranchPushRequest;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Git\Contract\ProtectedChanges;
use Intakt\Core\Git\Contract\ProtectedHeads;
use Intakt\Core\Git\Contract\PushedBranch;
use Intakt\Core\Git\UseCase\PushBranch\PushRecords;
use Intakt\Core\HandBack\Contract\AcceptedHandBack;
use Intakt\Core\Job\Contract\JobImages;
use Intakt\Core\Lanes\Contract\ClosedChangeCleanup;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Maintainer\Contract\MainAudits;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Review\Contract\BootHandOverRecovery;
use Intakt\Core\Review\Contract\BootHarnessAtMain;
use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\ChangeRequests;
use Intakt\Core\Review\Contract\ChangeReviewRequest;
use Intakt\Core\Review\Contract\ChangeReviews;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\EarlyOwnerAskRecovery;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\Labels;
use Intakt\Core\Review\Contract\LatestRoundStatus;
use Intakt\Core\Review\Contract\Panel;
use Intakt\Core\Review\Contract\PanelReviewer;
use Intakt\Core\Review\Contract\Panels;
use Intakt\Core\Review\Contract\PublicationHolds;
use Intakt\Core\Review\Contract\QueuedRound;
use Intakt\Core\Review\Contract\QuorumPolicy;
use Intakt\Core\Review\Contract\ReviewCycleRecovery;
use Intakt\Core\Review\Contract\ReviewerModel;
use Intakt\Core\Review\Contract\ReviewerRole;
use Intakt\Core\Review\Contract\ReviewRoundRecovery;
use Intakt\Core\Review\Contract\ReviewStatus;
use Intakt\Core\Review\Contract\ReviewTerms;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\SizeHandOverRecovery;
use Intakt\Core\Review\Contract\StartReviewAtHead;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictIdentity;
use Intakt\Core\Review\Contract\VerdictPublicationRecovery;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Core\Review\UseCase\PublishVerdict\ChangePublications;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishVerdict;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishVerdictHandler;
use Intakt\Core\Review\UseCase\PublishVerdict\VerdictForTheLoop;
use Intakt\Core\Review\UseCase\ReadVerdicts\StoredVerdicts;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Core\Review\UseCase\RunReviewRound\MirrorOpenedRoundStatusHandler;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Core\Watcher\Contract\ListedHeads;
use Intakt\Core\Watcher\Contract\PublishedReviews;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Core\Watcher\Domain\AdmissionDecision;
use Intakt\Core\Watcher\Domain\StartedRound;
use Intakt\Core\Watcher\Infrastructure\HeadCiObservations;
use Intakt\Core\Watcher\Infrastructure\ReviewSlots;
use Intakt\Core\Watcher\UseCase\AdmitHeads\AdmitHeads;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\FindChangedPullRequests;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\SeenListings;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\BootGate;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\BootResults;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\BootRetries;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\CancelledHeadStatus;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\ChangedHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\ChangesHandedToIntakt;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\DiscardedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\FailedHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\HeadBackOff;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\HeadDecisions;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\HeadLocks;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\HeadsWithoutRound;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\LookAtHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\MainCanaryClaims;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\MainChecks;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\OwnerApprovedHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\OwnerDecisionReads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\PendingHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\ProbeCanaries;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\PullRequestChecks;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\RoundStarts;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SettleHead;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SettleHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowCheckDetails;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowCheckIssue;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowCheckLedger;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowMainChecks;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowPullRequestChecks;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StaleVerdicts;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StartedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StatusMirrors;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchedProjects;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchPullRequests;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchPullRequestsHandler;
use Intakt\Plugin\Forge\Contract\AuthorTrust;
use Intakt\Plugin\Forge\Contract\ChangeAuthorship;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeLabels;
use Intakt\Plugin\Forge\Contract\ChangeText;
use Intakt\Plugin\Forge\Contract\CheckTestReports;
use Intakt\Plugin\Forge\Contract\CiStartNudges;
use Intakt\Plugin\Forge\Contract\ClosedPullRequestStop;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\MainCheckAlerts;
use Intakt\Plugin\Forge\Contract\MainCheckDurations;
use Intakt\Plugin\Forge\Contract\NewestOwnerDecision;
use Intakt\Plugin\Forge\Contract\OpenedChange;
use Intakt\Plugin\Forge\Contract\OpenFindingsWrites;
use Intakt\Plugin\Forge\Contract\Opening;
use Intakt\Plugin\Forge\Contract\OwnerApprovals;
use Intakt\Plugin\Forge\Contract\OwnerDecisionKind;
use Intakt\Plugin\Forge\Contract\OwnerHeadDecision;
use Intakt\Plugin\Forge\Contract\ProposedChange;
use Intakt\Plugin\Forge\Contract\RoundStatusMirror;
use Intakt\Plugin\GitHubForge\Domain\ExpectedInstallation;
use Intakt\Plugin\GitHubForge\Infrastructure\AppJwt;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubAuthorTrust;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubChangeLabels;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubChangeReads;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCheckTestReports;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiJobs;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiRuns;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubIssueComments;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubJobLogs;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubLabelWrites;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMainCheckAlerts;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMainCheckDurations;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubStatusLabels;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubStatusReads;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubWatchReads;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReadBack;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReader;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokenMinter;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\LogStamps;
use Intakt\Plugin\GitHubForge\Infrastructure\MarkedIssues;
use Intakt\Plugin\GitHubForge\Infrastructure\NextLinks;
use Intakt\Plugin\GitHubForge\Infrastructure\OutvotedLabels;
use Intakt\Plugin\GitHubForge\Infrastructure\PartIssueCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\PullRequestReads;
use Intakt\Plugin\GitHubForge\Infrastructure\TestsGateLine;
use Intakt\Plugin\GitHubForge\Infrastructure\TrustAnswers;
use Intakt\Plugin\GitHubForge\Infrastructure\TrustedPullRequestLabels;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use Intakt\Plugin\LocalGitForge\Contract\LocalRepository;
use Intakt\Plugin\LocalGitForge\Infrastructure\LocalGitForge;
use Intakt\Plugin\LocalGitForge\Infrastructure\NameStatusParser;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\LocalChangeReview;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\StartReviewAtHeadHandler;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Budget\GuardOverTheNetwork;
use Intakt\Tests\Core\Git\TemporaryRepository;
use Intakt\Tests\Core\Job\ReadyReviewProxy;
use Intakt\Tests\Core\Lanes\WithinTheSizeLimit;
use Intakt\Tests\Core\Review\SampleIdentity;
use Intakt\Tests\Core\Review\UseCase\PublishVerdict\ReadinessWorld;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Core\Watcher\Infrastructure\DeployAdmission;
use Intakt\Tests\Core\Watcher\Infrastructure\StalledRounds;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordingLogger;
use Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests\PassingCanaryBus;
use Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests\RecordingCommandBus;
use Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests\ReviewLaneOverRecordedCi;
use Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests\StandingQueryBus;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\FlippableOutageStatus;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\ScriptedConnectivity;
use LogicException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Contracts\HttpClient\ResponseInterface;

// One tick over recorded GitHub answers for two pull requests, because the ledger of a real tick is the evidence: #7 with CI still running, #8 with CI finished and green.
#[CoversNothing]
#[Group('persistence')]
final class WatchTickOverRecordedGitHubTest extends KernelTestCase
{
    private const string GREEN = '2222222222222222222222222222222222222222';

    private const string PUSHED = '3333333333333333333333333333333333333333';

    private const string CANCELLED = '1111111111111111111111111111111111111111';

    private const string GREEN_PULL = 'https://github.com/acme/widgets/pull/8';

    private EntityManagerInterface $entities;

    private string $firstHeadRuns = 'runs_in_progress.json';

    private bool $listingUnchanged = false;

    /** @var list<string> */
    private array $answered = [];

    private MockClock $tickClock;

    private RecordingLogger $tickLog;

    private string $listing = 'pulls_open.json';

    private ?ChangeLabels $steering = null;

    private ?ChangeAuthorship $authorship = null;

    private RecordedStatusOfPullRequest $status;

    private ReviewStatus $roundStatus = ReviewStatus::InReview;

    private ?LatestRoundStatus $latest = null;

    private bool $appAuthored = false;

    private string $branchActivity = 'activity_app_pushed_titled.json';

    private ?OwnerHeadDecision $ownerDecides = null;

    private string $repository = 'repo';

    private StandingQueryBus $queries;

    private ScriptedGitHub $github;

    private BufferingLogger $startLog;

    // None by default, because most tests count every line a tick writes.
    private string $mainRuns = 'runs_none.json';

    private string $greenHeadRuns = 'runs_green_head_2.json';

    private string $jobsOf = 'main';

    private ?MainCheckAlerts $alerts = null;

    // Off by default, because most tests count every line and every read a tick makes.
    private bool $measuresPullRequests = false;

    // Evidence E1 of #5287 over recorded GitHub answers and the SQLite ledger, because a build has no forge access: a tick with no open pull request records main's check durations once, and the status command shows the measured one.
    public function testATickWithoutOpenPullRequestsRecordsMainsCheckDurationsThatTheStatusCommandShows(): void
    {
        $this->listing = 'pulls_none.json';
        $this->mainRuns = 'main_ci_runs.json';

        $this->handler(new RecordingCommandBus())(new WatchPullRequests('alpha'));
        $this->handler(new RecordingCommandBus())(new WatchPullRequests('alpha'));

        self::assertSame([['run' => 31, 'attempt' => 2, 'completed_at' => '2026-11-02T09:26:20+00:00', 'seconds' => 1475]], $this->statusOf('alpha')['main_checks']);
        self::assertSame(2, preg_match_all('/ main_check_measured /', $this->recordedEvents()));
    }

    // Evidence E2 of #5429 and #5431 over recorded GitHub answers and job logs, the SQLite ledger and a local forge double, because a build has no forge access: main's first slow check files one issue and the next slow run updates it, each with the slowest test files and the gates test pass of its own run.
    public function testASlowMainCheckFilesOneIssueThatTheNextSlowRunUpdates(): void
    {
        $tracker = new ScriptedIssueTracker();
        $this->alerts = new GitHubMainCheckAlerts($tracker->calls(), new WatchedRepositories(['alpha' => ['github' => 'acme/widgets']]), new MarkedIssues($tracker->calls(), new GitHubMoments(), ScriptedIssueTracker::own(), new NullLogger()));
        $this->listing = 'pulls_none.json';
        $this->mainRuns = 'main_ci_runs.json';
        $this->handler(new RecordingCommandBus())(new WatchPullRequests('alpha'));
        $filed = $tracker->issues[0]['body'] ?? null;
        $this->mainRuns = 'main_ci_runs_newer.json';

        $this->handler(new RecordingCommandBus())(new WatchPullRequests('alpha'));
        $this->handler(new RecordingCommandBus())(new WatchPullRequests('alpha'));

        $writes = array_values(array_filter($tracker->requests, static fn (string $request): bool => !str_starts_with($request, 'GET ')));
        self::assertSame(['POST https://api.github.com/repos/acme/widgets/issues', 'PATCH https://api.github.com/repos/acme/widgets/issues/1'], $writes);
        self::assertSame('CI: the check on main runs over 17 minutes', $tracker->issues[0]['title'] ?? null);
        $body = $tracker->issues[0]['body'] ?? null;
        self::assertIsString($body);
        self::assertStringStartsWith('The `check` job of CI run 32 (attempt 1) on `main` took 17m 01s, over the 17-minute warning.', $body);
        self::assertIsString($filed);
        self::assertStringContainsString("\n\nThe slowest test files of CI run 31 (attempt 2):\n\n- `tests/Gates/RegistrationGateRoutesTest.php`: 58.4 seconds\n- `tests/Application/InstanceTest.php`: 45.7 seconds\n\nThe gates test pass ran.\n\n", $filed);
        self::assertStringContainsString("\n\nThe slowest test files of CI run 32 (attempt 1):\n\n- `tests/Application/InstanceTest.php`: 47.1 seconds\n- `tests/Journeys/Support/LiveRoundDriverTest.php`: 30.0 seconds\n\nThe gates test pass was skipped.\n\n", $body);
        self::assertSame(2, preg_match_all('/ slow_main_check_reported /', $this->recordedEvents()));
    }

    // Evidence of #5813 over the same recordings, because a build has no forge access: GitHub names no App and no label in its answer to the create, and further ticks after the one slow run file nothing more.
    public function testTicksAfterOneSlowMainCheckFileNoSecondIssueWhenGitHubLeavesTheLabelOut(): void
    {
        $tracker = new ScriptedIssueTracker();
        $tracker->storedOtherwise = ['labels' => []];
        $this->alerts = new GitHubMainCheckAlerts($tracker->calls(), new WatchedRepositories(['alpha' => ['github' => 'acme/widgets']]), new MarkedIssues($tracker->calls(), new GitHubMoments(), ScriptedIssueTracker::own(), new NullLogger()));
        $this->listing = 'pulls_none.json';
        $this->mainRuns = 'main_ci_runs.json';

        for ($tick = 1; $tick <= 3; ++$tick) {
            $this->handler(new RecordingCommandBus())(new WatchPullRequests('alpha'));
        }

        self::assertCount(1, $tracker->issues);
        self::assertSame(1, preg_match_all('/ slow_main_check_reported /', $this->recordedEvents()));
    }

    // Evidence E1 of #5288 over recorded GitHub answers and the SQLite ledger, because a build has no forge access: the first tick lists the open pull requests, the second records the check of #8's head once, and the status command shows it beside main's.
    public function testATickRecordsTheChecksOfTheOpenPullRequestsThatTheStatusCommandShows(): void
    {
        $this->mainRuns = 'main_ci_runs.json';
        $this->greenHeadRuns = 'pull_request_ci_runs_green_head.json';
        $this->measuresPullRequests = true;

        $this->handler(new RecordingCommandBus())(new WatchPullRequests('alpha'));
        $this->jobsOf = 'pull_request';
        $this->mainRuns = 'runs_none.json';
        $this->handler(new RecordingCommandBus())(new WatchPullRequests('alpha'));
        $this->handler(new RecordingCommandBus())(new WatchPullRequests('alpha'));

        $alpha = $this->statusOf('alpha');
        self::assertSame([['change' => self::GREEN_PULL, 'checks' => [['run' => 62, 'attempt' => 1, 'completed_at' => '2026-11-02T09:49:05+00:00', 'seconds' => 1120]]]], $alpha['pull_request_checks']);
        self::assertSame([1475], array_column(is_array($alpha['main_checks']) ? $alpha['main_checks'] : [], 'seconds'));
        self::assertSame(1, preg_match_all('/ pull_request_check_measured /', $this->recordedEvents()));
    }

    // Evidence E2 of #5430 and #5431 over recorded GitHub answers and job logs, the SQLite ledger and a local forge double, because a build has no forge access: the first slow head of #8 files nothing, the second files one issue naming both and the tests of the second, and the next tick writes nothing more.
    public function testTwoSlowHeadsOfOnePullRequestFileOneIssue(): void
    {
        $tracker = new ScriptedIssueTracker();
        $this->alerts = new GitHubMainCheckAlerts($tracker->calls(), new WatchedRepositories(['alpha' => ['github' => 'acme/widgets']]), new MarkedIssues($tracker->calls(), new GitHubMoments(), ScriptedIssueTracker::own(), new NullLogger()));
        $this->greenHeadRuns = 'pull_request_ci_runs_green_head.json';
        $this->jobsOf = 'pull_request';
        $this->measuresPullRequests = true;
        $this->handler(new RecordingCommandBus())(new WatchPullRequests('alpha'));
        $this->handler(new RecordingCommandBus())(new WatchPullRequests('alpha'));
        self::assertSame([], $tracker->filed());
        $this->listing = 'pulls_open_pushed_head.json';

        $this->handler(new RecordingCommandBus())(new WatchPullRequests('alpha'));
        $this->handler(new RecordingCommandBus())(new WatchPullRequests('alpha'));
        $this->handler(new RecordingCommandBus())(new WatchPullRequests('alpha'));

        $writes = array_values(array_filter($tracker->requests, static fn (string $request): bool => !str_starts_with($request, 'GET ')));
        self::assertSame(['POST https://api.github.com/repos/acme/widgets/issues'], $writes);
        self::assertSame('CI: the check on a pull request runs over 17 minutes', $tracker->issues[0]['title'] ?? null);
        $body = $tracker->issues[0]['body'] ?? null;
        self::assertIsString($body);
        self::assertStringContainsString('- `'.self::PUSHED.'` took 17m 01s in CI run 63 (attempt 1).', $body);
        self::assertStringContainsString('- `'.self::GREEN.'` before it took 18m 40s in CI run 62 (attempt 1).', $body);
        self::assertStringContainsString("\n\nThe slowest test files of CI run 63 (attempt 1):\n\n- `tests/Gates/TestsGateWorkersTest.php`: 72.3 seconds\n- `tests/Application/InstanceTest.php`: 46.0 seconds\n\nThe gates test pass ran.\n\n", $body);
        self::assertSame(1, preg_match_all('/ slow_pull_request_check_measured /', $this->recordedEvents()));
        self::assertSame(1, preg_match_all('/ slow_pull_request_check_reported /', $this->recordedEvents()));
    }

    // Evidence E1 of #3878 over a recorded tick, because a build has no forge access, so this stands in for the live pull request the owner checks after merge.
    public function testAPullRequestsTrustedSteeringLabelsReachTheQueuedRoundWithTheValueAppliedLast(): void
    {
        $pull = new RecordedPullRequestLabels('/repos/acme/widgets/issues/8', RecordedTrust::OWN_IDENTITY);
        $pull->applied('review:full', RecordedTrust::WRITER);
        $pull->applied('model:light', RecordedTrust::WRITER);
        $pull->applied('model:strong', RecordedTrust::WRITER);
        $pull->applied('model:standard', RecordedTrust::TRIAGE);
        $this->steering = $this->changeLabelsOver($pull);
        $commands = new RecordingCommandBus();

        $this->handler($commands)(new WatchPullRequests('alpha'));

        $stored = $this->entities->getRepository(StartedRound::class)->findOneBy(['change' => self::GREEN_PULL]);
        self::assertInstanceOf(StartedRound::class, $stored);
        self::assertSame(
            [['review:full', 'model:strong'], ['review:full', 'model:strong'], ['review:full', 'model:strong', 'model:standard'], ['Two values of one label family were set on this change. Only the one applied last counts, so Intakt removed: `model:light`. If you applied one of them again just now, apply it once more: the value applied last counts.']],
            [[...$commands->started[0]->start->labels], [...$stored->labels()], $pull->labels, $pull->comments],
        );
    }

    // Evidence E1 of #3944 over the real status adapter, because a build has no forge access and the owner checks the live pull request after merge.
    public function testThePullRequestWhoseRoundATickQueuesCarriesTheInReviewLabelBesideItsOtherLabelsAfterThatTick(): void
    {
        $this->status->applied('review:full', RecordedTrust::WRITER);
        $before = $this->status->labels;

        $this->handler(new RecordingCommandBus())(new WatchPullRequests('alpha'));

        self::assertSame([['review:full'], ['review:full', 'status:in-review'], []], [$before, $this->status->labels, $this->status->comments]);
    }

    public function testAPersonsStatusLabelOnAnUnchangedPullRequestWhoseReconcileFailedIsRestoredOnTheNextPassWithOneComment(): void
    {
        $this->status->applied('status:waiting-on-you', RecordedTrust::WRITER);
        $this->status->eventReadsToFail = 1;
        $commands = new RecordingCommandBus();
        try {
            $this->handler($commands)(new WatchPullRequests('alpha'));
            self::fail('The failed events read was swallowed.');
        } catch (ForgeReadFailed) {
            $afterTheFailure = [$this->status->labels, $this->status->comments];
        }

        $this->handler($commands)(new WatchPullRequests('alpha'));
        $this->handler($commands)(new WatchPullRequests('alpha'));

        self::assertSame([[['status:waiting-on-you'], []], ['status:in-review'], 1, 1], [$afterTheFailure, $this->status->labels, count($this->status->comments), count($commands->started)]);
    }

    public function testAStoredRoundThatMovesOnReplacesTheInReviewLabelOnTheNextPassOverAnUnchangedListingWithoutAComment(): void
    {
        $commands = new RecordingCommandBus();
        $this->handler($commands)(new WatchPullRequests('alpha'));
        $inReview = $this->status->labels;
        $this->roundStatus = ReviewStatus::WaitingOnYou;

        $this->handler($commands)(new WatchPullRequests('alpha'));

        self::assertSame([['status:in-review'], ['status:waiting-on-you'], [], 1], [$inReview, $this->status->labels, $this->status->comments, count($commands->started)]);
    }

    // Over the real stored round state, because only the recorded publication may move the label on.
    public function testAJudgedRoundWhosePublicationHasNotRunKeepsTheInReviewLabelUntilTheNextPassAfterItsPublication(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $this->latest = $fixture->latestStatus();
        $roundId = $this->judgedRound($fixture);
        $commands = new RecordingCommandBus();
        $this->handler($commands)(new WatchPullRequests('alpha'));
        $judged = $this->status->labels;
        $rounds = $fixture->transactions();
        // Pending, the owner ask on an approved protected head, because only a publication that waits on the owner moves the label.
        $rounds->recordPublication($rounds->stored($roundId), HeadStatus::Pending, OwnerFindings::None);
        $this->recordTheAskAtTheGreenHead($fixture, $roundId);

        $this->handler($commands)(new WatchPullRequests('alpha'));

        self::assertSame([['status:in-review'], ['status:waiting-on-you'], [], 1], [$judged, $this->status->labels, $this->status->comments, count($commands->started)]);
    }

    // Evidence E1 of #3945: the queued RoundOpened and the real publication handler over a scripted GitHub reconcile the label themselves, with no watcher pass at all, so the owner's live check after merge has a recorded counterpart; a published approval waits for CI or the merge, so it stays in review (#4932).
    public function testAPullRequestsLabelsBeforeARoundAfterQueueingAndAfterThePublicationHandlerPublishedTheStoredRoundFollowTheRound(): void
    {
        $this->status->applied('review:full', RecordedTrust::WRITER);
        $fixture = new RoundFixture(self::getContainer());
        $before = $this->status->labels;
        $roundId = $fixture->startFor(self::GREEN_PULL, $fixture->bus, 2);
        $opened = new MirrorOpenedRoundStatusHandler($fixture->transactions(), $this->recordedMirror($fixture));
        foreach ($fixture->bus->announced as $announced) {
            $opened($announced);
        }
        $queued = $this->status->labels;
        $this->judge($fixture);

        $this->publicationHandler($fixture)(new PublishVerdict($roundId));

        self::assertSame([['review:full'], ['review:full', 'status:in-review'], ['review:full', 'status:in-review'], []], [$before, $queued, $this->status->labels, $this->status->comments]);
    }

    // The close comes from the watcher's own listing, because the round started (so #8 has no pending head any more) before the pull request was closed or merged (#4932).
    /**
     * @param array<string, Verdict> $verdicts
     */
    #[DataProvider('publishedWaits')]
    public function testAJudgedReviewWhosePullRequestTheNextListingNoLongerNamesIsDoneOnTheBoardAndInWaitingForOwner(array $verdicts, ?HeadStatus $status, BoardColumn $waiting): void
    {
        // Built first, because the fixture empties the database.
        $fixture = new RoundFixture(self::getContainer());
        $commands = new RecordingCommandBus();
        $this->handler($commands)(new WatchPullRequests('alpha'));
        $this->publishedRound($fixture, $verdicts, $status);
        $before = $this->pages()->cardRead()->board()->countOf($waiting);
        $this->listing = 'pulls_open_without_8.json';

        $this->handler($commands)(new WatchPullRequests('alpha'));

        $cards = $this->pages()->cardRead()->board();
        self::assertSame([1, 0, 1], [$before, $cards->countOf($waiting), $cards->countOf(BoardColumn::Done)]);
        self::assertSame([], $this->pages()->statusBoardOf($fixture->ledger()->readInOrder())->cardsIn(BoardColumn::WaitingOnYou));
        self::assertSame(1, preg_match_all('/ head_forgotten \{[^}]*pull\\\\\/8/', $this->recordedEvents()));
    }

    // Reopened at the head it was closed at, because the watcher starts no new round for a head it already reviewed, so only the reopening line undoes the close (#4932).
    /**
     * @param array<string, Verdict> $verdicts
     */
    #[DataProvider('publishedWaits')]
    public function testAJudgedReviewWhosePullRequestIsReopenedAtTheSameHeadLeavesDone(array $verdicts, ?HeadStatus $status, BoardColumn $waiting): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $commands = new RecordingCommandBus();
        $this->handler($commands)(new WatchPullRequests('alpha'));
        $this->publishedRound($fixture, $verdicts, $status);
        $this->listing = 'pulls_open_without_8.json';
        $this->handler($commands)(new WatchPullRequests('alpha'));
        $this->listing = 'pulls_open.json';

        $this->handler($commands)(new WatchPullRequests('alpha'));

        $cards = $this->pages()->cardRead()->board();
        self::assertSame([1, 0], [$cards->countOf($waiting), $cards->countOf(BoardColumn::Done)]);
        self::assertSame(1, preg_match_all('/ head_reopened \{[^}]*pull\\\\\/8/', $this->recordedEvents()));
    }

    // Seen again by the release before (after a rollback), which records the seen row without the reopening line, so the next tick of this release finds the pull request already seen (#4932).
    /**
     * @param array<string, Verdict> $verdicts
     */
    #[DataProvider('publishedWaits')]
    public function testAJudgedReviewWhoseReopeningTheReleaseBeforeListedLeavesDoneOnTheNextTick(array $verdicts, ?HeadStatus $status, BoardColumn $waiting): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $commands = new RecordingCommandBus();
        $this->handler($commands)(new WatchPullRequests('alpha'));
        $this->publishedRound($fixture, $verdicts, $status);
        $this->listing = 'pulls_open_without_8.json';
        $this->handler($commands)(new WatchPullRequests('alpha'));
        $this->listing = 'pulls_open.json';
        $find = new FindChangedPullRequests($this->reads(new MockClock('2026-11-02T10:00:00+00:00')), new SeenListings($this->entities, new LockFactory(new InMemoryStore())), new RecordingLogger());
        $find->recordListing('alpha', $find->fetchListing('alpha'));

        $this->handler($commands)(new WatchPullRequests('alpha'));

        $cards = $this->pages()->cardRead()->board();
        self::assertSame([1, 0], [$cards->countOf($waiting), $cards->countOf(BoardColumn::Done)]);
        self::assertSame(1, preg_match_all('/ head_reopened \{[^}]*pull\\\\\/8/', $this->recordedEvents()));
    }

    public function testAPullRequestReopenedOnceGetsNoSecondReopeningLineOnTheNextTick(): void
    {
        $commands = new RecordingCommandBus();
        $this->handler($commands)(new WatchPullRequests('alpha'));
        $this->listing = 'pulls_open_without_8.json';
        $this->handler($commands)(new WatchPullRequests('alpha'));
        $this->listing = 'pulls_open.json';
        $this->handler($commands)(new WatchPullRequests('alpha'));

        $this->handler($commands)(new WatchPullRequests('alpha'));

        self::assertSame(1, preg_match_all('/ head_reopened \{[^}]*pull\\\\\/8/', $this->recordedEvents()));
    }

    public function testAPullRequestListedForTheFirstTimeGetsNoReopeningLine(): void
    {
        $this->handler(new RecordingCommandBus())(new WatchPullRequests('alpha'));

        self::assertStringNotContainsString('head_reopened', $this->recordedEvents());
    }

    /**
     * @return iterable<string, array{array<string, Verdict>, ?HeadStatus, BoardColumn}>
     */
    public static function publishedWaits(): iterable
    {
        yield 'request for changes, then closed' => [['Look at part 1.' => new Verdict(Decision::Changes, [new Finding('F1', Severity::P1, 'src/Thing.php', 3, null, 'The thing breaks on an empty list.', FixableBy::Developer, false, null, null)], [], [])], null, BoardColumn::InReview];
        // Pending, because only an owner ask on an approved protected head publishes it.
        yield 'owner ask, then merged' => [[], HeadStatus::Pending, BoardColumn::WaitingOnYou];
    }

    // Evidence E1 of #5128 over the recorded listing and the real label adapter, because a build has no forge access: the label and the board read one status, and the owner's approval moves both on in the pass that reads it, at the same head.
    #[DataProvider('ownerFindingsSettled')]
    public function testAnOpenOwnerFindingOnTheListedHeadWaitsOnYouUntilThePassThatReadsTheOwnersApprovalAtTheSameHead(HeadStatus $published, BoardColumn $settled): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $this->latest = $fixture->latestStatus();
        $commands = new RecordingCommandBus();
        $this->handler($commands)(new WatchPullRequests('alpha'));
        $this->ownerRoundAtTheGreenHead($fixture, $published);

        $this->handler($commands)(new WatchPullRequests('alpha'));
        $waiting = [$this->status->labels, $this->pages()->cardRead()->board()->countOf(BoardColumn::WaitingOnYou)];
        $this->ownerDecides = new OwnerHeadDecision(OwnerDecisionKind::Approval, new DateTimeImmutable('2026-11-02T09:45:00+00:00'));
        $this->handler($commands)(new WatchPullRequests('alpha'));

        $board = $this->pages()->cardRead()->board();
        self::assertSame([[['status:waiting-on-you'], 1], ['status:in-review'], 0, 1, []], [$waiting, $this->status->labels, $board->countOf(BoardColumn::WaitingOnYou), $board->countOf($settled), $this->status->comments]);
    }

    // Evidence E1 of #4921 over the recorded listing and the real label adapter, because a build has no forge access: the protected head shows waiting on you in the label and the board until the pass that reads the owner's approval, which moves both on at the same head.
    public function testAProtectedHeadLeavesWaitingOnYouInTheLabelAndTheBoardOnThePassThatReadsItsApproval(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $this->latest = $fixture->latestStatus();
        $commands = new RecordingCommandBus();
        $this->handler($commands)(new WatchPullRequests('alpha'));
        $this->protectedRoundAtTheGreenHead($fixture);

        $this->handler($commands)(new WatchPullRequests('alpha'));
        $waiting = [$this->status->labels, $this->pages()->cardRead()->board()->countOf(BoardColumn::WaitingOnYou)];
        $this->ownerDecides = new OwnerHeadDecision(OwnerDecisionKind::Approval, new DateTimeImmutable('2026-11-02T09:45:00+00:00'));
        $this->handler($commands)(new WatchPullRequests('alpha'));

        $board = $this->pages()->cardRead()->board();
        self::assertSame([[['status:waiting-on-you'], 1], ['status:in-review'], 0, 1, []], [$waiting, $this->status->labels, $board->countOf(BoardColumn::WaitingOnYou), $board->countOf(BoardColumn::Done), $this->status->comments]);
    }

    /**
     * @return iterable<string, array{HeadStatus, BoardColumn}>
     */
    public static function ownerFindingsSettled(): iterable
    {
        // Success, because a split approval publishes it beside an owner-only finding.
        yield 'owner-only finding under an approval' => [HeadStatus::Success, BoardColumn::Done];
        // In review after the approval, because the builder takes over the request for changes once the owner settled the floor.
        yield 'owner floor finding under a request for changes' => [HeadStatus::Failure, BoardColumn::InReview];
    }

    // Evidence E1 of #5195 over recorded GitHub answers and the SQLite ledger, because a build has no forge access: the listing answers 304, the pending head's scheduled row is gone, and its finished CI is read again.
    #[DataProvider('finishedCiOfAPendingHead')]
    public function testAPendingHeadWhoseCiFinishesIsReadAgainOnAnUnchangedListingAndRecordsItsOutcome(string $runs, string $line, int $rounds): void
    {
        $commands = new RecordingCommandBus();
        $handler = $this->handler($commands);
        $handler(new WatchPullRequests('alpha'));
        $this->entities->getConnection()->executeStatement('DELETE FROM watcher_pending_head');
        $this->entities->clear();
        $this->listingUnchanged = true;
        $this->firstHeadRuns = $runs;
        $this->tickClock->modify('+61 seconds');
        $this->answered = [];

        $handler(new WatchPullRequests('alpha'));

        $listed = $this->firstAnswerLike('#^304 .*/pulls\?#');
        $ciRead = $this->firstAnswerLike('#^200 .*/actions/runs\?.*head_sha='.self::CANCELLED.'#');
        self::assertIsInt($listed);
        self::assertIsInt($ciRead);
        self::assertLessThan($ciRead, $listed);
        $events = $this->recordedEvents();
        self::assertSame(1, preg_match_all('/ head_pending \{[^}]*pull\\\\\/7/', $events));
        self::assertSame(1, preg_match_all('/ '.$line.' \{[^}]*pull\\\\\/7/', $events));
        self::assertMatchesRegularExpression('/ head_pending \{[^}]*pull\\\\\/7.* '.$line.' \{[^}]*pull\\\\\/7/s', $events);
        self::assertCount(1 + $rounds, $commands->started);
        $logged = array_find($this->tickLog->logged, static fn (array $record): bool => 'A head waited for its CI without a pending row, so it is read again.' === $record[0]);
        self::assertIsArray($logged);
        self::assertSame(['pending_row_missing', 'unchanged'], [$logged[1]['cause'], $logged[1]['listing']]);
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function finishedCiOfAPendingHead(): iterable
    {
        yield 'green' => ['runs_green.json', 'round_queued', 1];
        yield 'red' => ['runs_failed.json', 'head_red', 0];
    }

    public function testATickOverTwoRecordedPullRequestsRecordsOnePendingHeadAndQueuesOneRound(): void
    {
        $commands = new RecordingCommandBus();

        $this->handler($commands)(new WatchPullRequests('alpha'));

        self::assertCount(1, $commands->started);
        self::assertSame(self::GREEN, $commands->started[0]->head->hash);
        $events = $this->recordedEvents();
        self::assertSame(1, preg_match_all('/ head_pending \{[^}]*pull\\\\\/7/', $events));
        self::assertSame(1, preg_match_all('/ round_queued \{[^}]*pull\\\\\/8/', $events));
        self::assertSame(2, preg_match_all('/ change_not_handed_to_intakt /', $events));
        self::assertStringContainsString('4 events', $events);
    }

    public function testATickQueuesTheRoundWithTheTitleGitHubReturnedForThePullRequestFollowedByTheConfiguredInstruction(): void
    {
        $commands = new RecordingCommandBus();

        $this->handler($commands)(new WatchPullRequests('alpha'));

        self::assertSame(["fix: keep the watched title in the task\n\nReview it."], array_map(static fn (StartReviewAtHead $start): string => $start->start->task, $commands->started));
    }

    // Evidence of #4967, #5102 and #6210 over the real author check: GitHub names an App as #8's author and its branch activity shows the App's own push and who pushed the head (while the App's collaborator permission reads `none`), so the boot gate lets its head boot and the stored round's task holds its title and description.
    #[DataProvider('trustedPushersOfAnAppsHead')]
    public function testATickStoresTheRoundOfATrustedAppsPullRequestWithItsTitleAndDescriptionAfterBootingItsHead(string $activity): void
    {
        $this->appAuthored = true;
        $this->branchActivity = $activity;
        $checkout = new TemporaryRepository();
        $checkout->commitFile('README.md', "base\n");
        $checkout->checkoutNewBranch('feature');
        $head = $checkout->commitFile('src/Part.php', "<?php\n");
        $checkout->checkout('main');
        $this->repository = $checkout->path;
        $commands = new RecordingCommandBus();

        try {
            $this->handler($commands)(new WatchPullRequests('alpha'));
            $booted = array_map(static fn (BootHarnessAtMain $boot): array => [$boot->head->change?->value, $boot->head->commit->hash], $this->queries->bootedHeads);
            $queuedHeads = array_map(static fn (StartReviewAtHead $start): string => $start->head->hash, $commands->started);
            $queued = $this->startRoundOf($commands->started, $head);
            $tasks = $this->entities->getConnection()->fetchFirstColumn('SELECT task FROM review_round');
            new LocalGitForge(LocalRepository::existingAt($checkout->path, 'main'), new NameStatusParser())->removeSnapshot($queued->checkoutRoot);
        } finally {
            $checkout->remove();
        }

        self::assertSame([[self::GREEN_PULL, self::GREEN]], $booted);
        self::assertSame([self::GREEN], $queuedHeads);
        self::assertSame(["fix: part 1 of the split\n\nPart 1 of 2 of the split change.\n\nReview it."], $tasks);
        self::assertSame(0, preg_match_all('/ head_boot_skipped /', $this->recordedEvents()));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function trustedPushersOfAnAppsHead(): iterable
    {
        yield 'the App itself' => ['activity_app_pushed_titled.json'];
        yield 'a person with write access after the App' => ['activity_app_then_writer_titled.json'];
        yield 'another App after the App' => ['activity_app_then_other_app_titled.json'];
    }

    public function testAReadersPushStoresTheTrustNoticeReasonWithTheRoundStartAndTheInstructionAlone(): void
    {
        $this->appAuthored = true;
        $this->branchActivity = 'activity_app_then_reader_titled.json';
        $checkout = new TemporaryRepository();
        $checkout->commitFile('README.md', "base\n");
        $checkout->checkoutNewBranch('feature');
        $head = $checkout->commitFile('src/Part.php', "<?php\n");
        $checkout->checkout('main');
        $this->repository = $checkout->path;
        $commands = new RecordingCommandBus();

        try {
            $this->handler($commands)(new WatchPullRequests('alpha'));
            $queued = $this->startRoundOf($commands->started, $head);
            $tasks = $this->entities->getConnection()->fetchFirstColumn('SELECT task FROM review_round');
            new LocalGitForge(LocalRepository::existingAt($checkout->path, 'main'), new NameStatusParser())->removeSnapshot($queued->checkoutRoot);
        } finally {
            $checkout->remove();
        }

        $ledger = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);
        $starts = array_map(static fn (RecordedEvent $row): mixed => json_decode($row->event->payload, true, flags: JSON_THROW_ON_ERROR), iterator_to_array($ledger->readOfKind(LedgerEventKind::ReviewStarted), false));
        self::assertSame(['unconfirmed_trust'], array_column($starts, 'published_text_left_out'));
        self::assertSame(['Review it.'], $tasks);
    }

    // Evidence E1 of #5088 on the production path: the recorded listing still names #8 open and green, and it is merged before the tick's own state read, so the tick dispatches no start, which is the only step that reads a diff.
    public function testAPullRequestMergedBeforeTheTickReadsItQueuesNoStartReadsNoDiffAndWritesNoVerdict(): void
    {
        $checkout = $this->checkout();
        $commands = new RecordingCommandBus();
        $this->github->pullState = 'closed';
        $this->github->pullMerged = true;

        try {
            $this->handler($commands)(new WatchPullRequests('alpha'));
        } finally {
            $checkout->remove();
        }

        self::assertSame([], $commands->started);
        self::assertSame([['info', 'The pull request {change} of {project} is {state}, so its review at {head} stops before its diff is read.', ['change' => self::GREEN_PULL, 'project' => 'alpha', 'state' => 'merged', 'head' => self::GREEN]]], $this->startLog->cleanLogs());
        self::assertSame([[], 0], [$this->github->writes, $this->entities->getConnection()->fetchOne('SELECT COUNT(*) FROM review_round')]);
    }

    // Evidence of #5089: #8 stays open, but its head has the base's tree, so the real start handler reads an empty diff; the tick records it as the head's failure and stores no round, so no finding is written against the change.
    public function testAnOpenPullRequestWithAnEmptyDiffRecordsAnInputErrorWithoutAReviewFinding(): void
    {
        $checkout = $this->checkout();
        $head = $checkout->commitEmpty('chore: nothing changes');
        $commands = new RecordingCommandBus();
        $commands->whileStarting = function (StartReviewAtHead $start) use ($head): void {
            $this->startRoundOf([$start], $head);
        };

        try {
            $this->handler($commands)(new WatchPullRequests('alpha'));
        } finally {
            $checkout->remove();
        }

        self::assertSame(1, preg_match_all('/ head_failed \{[^}]*pull\\\\\/8[^}]*review input is empty/', $this->recordedEvents()));
        self::assertSame(0, $this->entities->getConnection()->fetchOne('SELECT COUNT(*) FROM review_round'));
        self::assertSame([], $this->github->writes);
    }

    // Evidence E1 of #5088 in a forced order, because repeated runs prove no interleaving: #8 is open when its start reads it, its round is judged, and it is merged before the publication, which then posts neither the verdict comment nor the intakt/review status.
    public function testAPullRequestOpenAtItsStartAndMergedBeforeItsPublicationGetsNoVerdictCommentOrStatus(): void
    {
        // Built first, because the fixture empties the database.
        $fixture = new RoundFixture(self::getContainer());
        $checkout = $this->checkout();
        $head = $checkout->commitFile('src/Part.php', "<?php\n");
        $commands = new RecordingCommandBus();
        $reviews = self::createStub(ChangeReviews::class);
        $reviews->method('start')->willReturnCallback(static fn (ChangeReviewRequest $request): string => $fixture->startFor($request->round->change, $fixture->bus, 2));

        try {
            $this->handler($commands)(new WatchPullRequests('alpha'));
            $queued = $this->startRoundOf($commands->started, $head, $reviews);
            new LocalGitForge(LocalRepository::existingAt($checkout->path, 'main'), new NameStatusParser())->removeSnapshot($queued->checkoutRoot);
        } finally {
            $checkout->remove();
        }

        $this->judge($fixture);
        $this->github->pullState = 'closed';
        $this->github->pullMerged = true;
        $this->publicationHandler($fixture)(new PublishVerdict($queued->roundId));

        self::assertSame([], $this->startLog->cleanLogs());
        self::assertSame([['info', 'The pull request {change} is {state}, so the verdict on {head} is not published.', ['change' => self::GREEN_PULL, 'state' => 'merged', 'head' => SampleIdentity::HEAD]]], $this->github->log->cleanLogs());
        self::assertSame([[], null], [$this->github->writes, $fixture->transactions()->stored($queued->roundId)->publishedAt()]);
    }

    public function testATickQueuesTheRoundOfAHeadWhoseQueuedRunANewerGreenRunOfTheSameOriginReplaced(): void
    {
        $this->firstHeadRuns = 'runs_queued_and_newer_green.json';
        $commands = new RecordingCommandBus();

        $this->handler($commands)(new WatchPullRequests('alpha'));

        self::assertCount(2, $commands->started);
        $events = $this->recordedEvents();
        self::assertSame(0, preg_match_all('/ head_pending /', $events));
        self::assertSame(1, preg_match_all('/ round_queued \{[^}]*pull\\\\\/7/', $events));
    }

    public function testATickRecordsAHeadWhoseOnlyRunWasCancelledAndNeverReplacedAsRedWithTheCancelledReason(): void
    {
        $this->firstHeadRuns = 'runs_cancelled.json';
        $commands = new RecordingCommandBus();

        $this->handler($commands)(new WatchPullRequests('alpha'));

        $events = $this->recordedEvents();
        self::assertSame(0, preg_match_all('/ head_pending /', $events));
        self::assertSame(1, preg_match_all('/ head_red \{[^}]*pull\\\\\/7[^}]*"cause":"ci_cancelled","reason":"The CI run was cancelled and no newer run replaced it\."/', $events));
        self::assertCount(1, $commands->started);
        self::assertSame(self::GREEN, $commands->started[0]->head->hash);
    }

    // Evidence E1 of #4793 over the real GitHub forge, because a build has no forge access: the tick posts the red status on the cancelled head itself, with no comment, and nothing on the green head beside it.
    public function testAnUnreplacedCancellationPublishesAFailedReviewStatusOnTheExactHead(): void
    {
        $this->firstHeadRuns = 'runs_cancelled.json';

        $this->handler(new RecordingCommandBus())(new WatchPullRequests('alpha'));

        self::assertSame([['POST https://api.github.com/repos/acme/widgets/statuses/'.self::CANCELLED, ['state' => 'failure', 'context' => 'intakt/review', 'description' => 'The CI run was cancelled and no newer run replaced it.']]], $this->github->writes);
    }

    // The repository is configured in another case than GitHub lists it, because the push builds its address from the configuration and the listing takes GitHub's.
    public function testATickRecordsThePullRequestIntaktCreatedAsHandedToIntaktAndNotTheOneItOnlyUpdated(): void
    {
        $ledger = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);
        $records = new PushRecords($ledger);
        $github = new ScriptedGitHub();
        $github->createdNumber = 7;
        $opener = $github->opener('alpha', 'Acme/Widgets');
        $records->open($this->pushOf('feature/7', '1'), $this->pushedOnMain(str_repeat('1', 40)), $opener->openOrUpdate(new ProposedChange('alpha', 'feature/7', 'main', new ChangeText('Seven', 'E1'))));
        // Seeded as an older line, because the opener now refuses the loop's #8 instead of updating it, and the ledger still holds such lines from before.
        $records->open($this->pushOf('feature/8', '2'), $this->pushedOnMain(self::GREEN), new OpenedChange(new ChangeId('https://github.com/Acme/Widgets/pull/8'), Opening::Updated));

        $this->handler(new RecordingCommandBus())(new WatchPullRequests('alpha'));

        $events = $this->recordedEvents();
        self::assertSame(['POST'], array_map(static fn (array $write): string => explode(' ', $write[0])[0], $github->writes));
        self::assertSame(1, preg_match_all('/ change_handed_to_intakt /', $events));
        self::assertSame(1, preg_match_all('/ change_handed_to_intakt \{[^}]*pull\\\\\/7/', $events));
    }

    // No record of Intakt for #8, because the loop's own pull requests have none and only the author GitHub sets can tell them apart.
    public function testATickRecordsThePullRequestTheAppOpenedAsHandedToIntaktAndTheLoopsOwnAsNotHandedToIntakt(): void
    {
        $ledger = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);
        $github = new ScriptedGitHub();
        $github->createdNumber = 7;
        new PushRecords($ledger)->open($this->pushOf('feature/7', '1'), $this->pushedOnMain(str_repeat('1', 40)), $github->opener('alpha', 'acme/widgets')->openOrUpdate(new ProposedChange('alpha', 'feature/7', 'main', new ChangeText('Seven', 'E1'))));

        $this->handler(new RecordingCommandBus())(new WatchPullRequests('alpha'));

        $events = $this->recordedEvents();
        self::assertSame(1, preg_match_all('/ change_handed_to_intakt \{[^}]*pull\\\\\/7/', $events));
        self::assertSame(0, preg_match_all('/ change_handed_to_intakt \{[^}]*pull\\\\\/8/', $events));
        self::assertSame(1, preg_match_all('/ change_not_handed_to_intakt \{[^}]*pull\\\\\/8/', $events));
        self::assertSame(0, preg_match_all('/ change_not_handed_to_intakt \{[^}]*pull\\\\\/7/', $events));
    }

    // The first push stops after GitHub created #7 and before `change_opened`, so only the retry writes the record; it says `updated_own`, which leaves the hand-over to the author the forge names.
    public function testATickRecordsAPullRequestTheAppCreatedBeforeAnInterruptedPushAsHandedToIntakt(): void
    {
        $authorship = self::createStub(ChangeAuthorship::class);
        $authorship->method('isCreatedByIntakt')->willReturnCallback(static fn (ChangeId $change): bool => str_ends_with($change->value, '/pull/7'));
        $this->authorship = $authorship;
        $ledger = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);
        $records = new PushRecords($ledger);
        $github = new ScriptedGitHub();
        $github->createdNumber = 7;
        $opener = $github->opener('alpha', 'acme/widgets');
        $proposal = new ProposedChange('alpha', 'feature/7', 'main', new ChangeText('Seven', 'E1'));
        $push = $this->pushOf('feature/7', '1');
        $records->intendChange($push, str_repeat('1', 40));
        $opener->openOrUpdate($proposal);
        $github->openPulls = [['number' => 7, 'head' => ['ref' => 'feature/7'], 'base' => ['ref' => 'main'], 'user' => ['login' => 'intakt[bot]', 'type' => 'Bot']]];
        $records->intendChange($push, str_repeat('1', 40));
        $records->open($push, $this->pushedOnMain(str_repeat('1', 40)), $opener->openOrUpdate($proposal));

        $this->handler(new RecordingCommandBus())(new WatchPullRequests('alpha'));

        $events = $this->recordedEvents();
        self::assertSame(['POST', 'PATCH'], array_map(static fn (array $write): string => explode(' ', $write[0])[0], $github->writes));
        self::assertSame(1, preg_match_all('/ change_opened \{[^}]*"opening":"updated_own"/', $events));
        self::assertSame(1, preg_match_all('/ change_handed_to_intakt \{[^}]*pull\\\\\/7/', $events));
    }

    protected function setUp(): void
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        $this->entities = $entities;
        EmptyDatabase::rowsIn(self::getContainer());
        $this->status = new RecordedStatusOfPullRequest('/repos/acme/widgets/issues/8', RecordedTrust::OWN_IDENTITY);
        $this->github = new ScriptedGitHub();
        $this->startLog = new BufferingLogger();
    }

    // A clone with a branch beside main, watched as the project's repository, so the start fetches and diffs nothing it did not make.
    private function checkout(): TemporaryRepository
    {
        $checkout = new TemporaryRepository();
        $checkout->commitFile('README.md', "base\n");
        $checkout->checkoutNewBranch('feature');
        $this->repository = $checkout->path;

        return $checkout;
    }

    // The real read of the labels over the recorded pull request, so the permission answer and the family rule decide what reaches the round; the permissions are the ones recorded for `acme/widget`, because the listing's fixtures name `acme/widgets`.
    private function changeLabelsOver(RecordedPullRequestLabels $pull): GitHubChangeLabels
    {
        $identity = new RecordedTrust(TrustChecks::clock())->client();
        $http = new MockHttpClient(static fn (string $method, string $url, array $options): ResponseInterface => $pull->answers((string) parse_url($url, PHP_URL_PATH))
            ? $pull->answer($method, (string) parse_url($url, PHP_URL_PATH), is_string($options['body'] ?? null) ? $options['body'] : '')
            : $identity->request($method, str_replace('/repos/acme/widgets/', '/repos/acme/widget/', $url), $options), 'https://api.github.com');
        $wiring = TrustChecks::wiring($http);
        $repositories = new WatchedRepositories(['alpha' => ['github' => 'acme/widgets']]);
        $outvoted = new OutvotedLabels(new GitHubLabelWrites($wiring->calls, $wiring->tokens), new GitHubIssueComments($wiring->calls, $wiring->tokens, $repositories, '12345'), new NullLogger());

        return new GitHubChangeLabels(new TrustedPullRequestLabels($pull, $wiring->check, $repositories), $outvoted, new NullLogger());
    }

    private function pushOf(string $branch, string $head): BranchPushRequest
    {
        return new BranchPushRequest('alpha', 'repo', 'origin', $branch, new AcceptedHandBack(null, str_repeat($head, 40), 0), new ChangeText('Title', 'E1'));
    }

    private function pushedOnMain(string $head): PushedBranch
    {
        return new PushedBranch($head, 'refs/heads/main', 0);
    }

    private function handler(RecordingCommandBus $commands): WatchPullRequestsHandler
    {
        $clock = $this->tickClock = new MockClock('2026-11-02T10:00:00+00:00');
        $locks = new LockFactory(new InMemoryStore());
        $logger = $this->tickLog = new RecordingLogger();
        $ledgerStore = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledgerStore);
        $ledger = new WatcherLedger($ledgerStore);
        $pending = new PendingHeads($this->entities, $clock);
        $rounds = new StartedRounds($this->entities, $pending, new DiscardedRounds($commands, $logger));
        $reads = $this->reads($clock);
        $find = new FindChangedPullRequests($reads, new SeenListings($this->entities, $locks), $logger);
        $doctrine = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $doctrine);
        $redactor = self::createStub(Redactor::class);
        $redactor->method('redact')->willReturnArgument(0);
        $installWide = new DoctrineInstallWideFailures($this->entities, $doctrine, new DoctrineHolds($this->entities, $clock), $clock, $logger);
        $online = new ScriptedConnectivity();
        $slots = new ReviewSlots($this->entities, new LockFactory(new InMemoryStore()), 10, new StalledRounds(), new DeployAdmission());
        $backOff = new HeadBackOff(new FailedHeads($pending, $ledger, $clock, $redactor, $this->entities->getConnection(), $installWide, $logger, $doctrine, $slots), $pending, $doctrine, $logger, $online);
        $decisions = new HeadDecisions(new AdmitHeads($reads, $reads, new AdmissionDecision(), $clock, $logger), new AdmissionDecision(), $backOff, new HeadCiObservations($this->entities, $clock));
        $steering = $this->steering;
        if (!$steering instanceof ChangeLabels) {
            $steering = self::createStub(ChangeLabels::class);
            $steering->method('steeringOf')->willReturn(new Labels());
        }
        $lane = new ReviewLaneOverRecordedCi($reads, $this->entities, $clock, $logger, self::getContainer()->get(PublicationHolds::class), new LockFactory(new InMemoryStore()), self::createStub(CiStartNudges::class), self::createStub(ChangeRequests::class), $reads);
        $admission = $lane->admission();
        $queue = $lane->queue();
        $starts = new RoundStarts($commands, $rounds, $ledger, $steering, GuardOverTheNetwork::of(new FlippableOutageStatus(), $clock), $admission, $queue, $this->closedStop(), $slots, new ReadyReviewProxy());
        $recorded = new VerdictIdentity(new CommitRange(new CommitId(str_repeat('f', 40)), new CommitId(self::GREEN)), ReviewTerms::of('Review it.', 'bin/check', $this->panel()));
        $queries = new StandingQueryBus($recorded, $this->entities);
        $this->queries = $queries;
        // Main's boot and canary lines go to ledgers of their own, because the test counts only the lines of the two heads.
        $authors = $this->authors();
        $gate = new BootGate($queries, $authors, new BootResults($queries, $this->entities, $clock, new WatcherLedger(new InMemoryLedger()), $redactor, $logger, $doctrine, new LockFactory(new InMemoryStore())), $ledger, $logger, self::createStub(JobImages::class), new ProbeCanaries(new PassingCanaryBus(), new WatcherLedger(new InMemoryLedger()), $redactor, $logger, new MainCanaryClaims($this->entities, $clock)), new BootRetries($ledgerStore), $clock);
        $cancelled = new CancelledHeadStatus(new PublishedReviews(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']), new HandedOverChanges($ledgerStore)), $ledger, $this->github->forge(), $rounds, $this->entities, $logger);
        $settle = new SettleHeads(new SettleHead($gate, new StaleVerdicts($queries, $commands, $rounds, $ledger, self::createStub(OpenFindingsWrites::class)), new HeadsWithoutRound($ledger, $pending, $queue), $starts, $cancelled, new BootRetries($ledgerStore)), $starts, $backOff, $decisions);
        $projects = new WatchedProjects(['alpha' => ['repository' => $this->repository, 'base' => 'main', 'task' => 'Review it.', 'github' => 'acme/widgets']], $this->changeReads($clock), $authors);

        $latest = $this->latest;
        if (!$latest instanceof LatestRoundStatus) {
            $latest = self::createStub(LatestRoundStatus::class);
            $latest->method('of')->willReturnCallback(fn (): ReviewStatus => $this->roundStatus);
        }
        $approvals = self::createStub(OwnerApprovals::class);
        $approvals->method('newestDecisionOn')->willReturnCallback(fn (): NewestOwnerDecision => new NewestOwnerDecision($this->ownerDecides));
        $statuses = new StatusMirrors($find, $rounds, new RoundStatusMirror($latest, $locks, $logger, $this->statusLabels()), new OwnerApprovedHeads(new WatchedHeads($ledgerStore), $approvals, new ChangePublications(new LockFactory(new InMemoryStore())), $ledger, $redactor, new OwnerDecisionReads(new ArrayAdapter(), $clock)), self::createStub(EarlyOwnerAskRecovery::class), self::createStub(ReviewCycleRecovery::class), self::createStub(SizeHandOverRecovery::class), self::createStub(BootHandOverRecovery::class), self::createStub(VerdictPublicationRecovery::class), self::createStub(ReviewRoundRecovery::class), $logger);

        $slowChecks = new SlowCheckLedger($ledgerStore);
        $slowCheckIssue = new SlowCheckIssue($this->alerts ?? self::createStub(MainCheckAlerts::class), $slowChecks, $locks, $logger);
        $slowCheckDetails = new SlowCheckDetails($this->alerts instanceof MainCheckAlerts ? $this->checkTestReports($clock) : self::createStub(CheckTestReports::class), $logger);

        return new WatchPullRequestsHandler($projects, new ChangedHeads($find, $pending, $ledger, $this->entities->getConnection(), new ChangesHandedToIntakt($ledgerStore, $ledger, $this->authorship ?? self::createStub(ChangeAuthorship::class), $logger, $commands), $queue, self::createStub(ClosedChangeCleanup::class), $slots, $rounds, $clock, $logger), new LookAtHeads(new HeadLocks($pending, $locks, $installWide, $logger), $decisions, $admission, $settle, $logger, $slots, new WithinTheSizeLimit(), $backOff), $statuses, $online, new MainChecks($this->mainCheckDurations($clock), $ledger, $locks, $logger, new SlowMainChecks($slowCheckIssue, $slowCheckDetails, $slowChecks, $logger)), new PullRequestChecks($this->measuresPullRequests ? $this->mainCheckDurations($clock) : self::createStub(MainCheckDurations::class), $find, $ledger, $locks, new ArrayAdapter(), $clock, $logger, new SlowPullRequestChecks($slowCheckIssue, $slowCheckDetails, $slowChecks, $logger)), self::createStub(ReworkHolds::class), self::createStub(MainAudits::class));
    }

    // Recorded with the status the publication would send, or the one given, because an owner ask sends pending.
    /**
     * @param array<string, Verdict> $verdicts
     */
    private function publishedRound(RoundFixture $fixture, array $verdicts, ?HeadStatus $status): void
    {
        $vendor = new VerdictPerRole($verdicts);
        $roundId = $fixture->startFor(self::GREEN_PULL, $fixture->bus, 2);
        foreach ($fixture->bus->messages as $message) {
            $fixture->deliver($message, $vendor);
        }
        foreach ($fixture->judgings() as $judging) {
            $fixture->judge($vendor)($judging);
        }
        $rounds = $fixture->transactions();
        $round = $rounds->stored($roundId);
        $verdictsForTheLoop = new VerdictForTheLoop(new StoredVerdicts(self::getContainer()->get('serializer.stored')), $fixture->findingStore(), new RoundLedgerReading($fixture->ledger(), $fixture->ledgerPayloads(), new ConfiguredPrices([])), new ChangeDecision());
        $rounds->recordPublication($round, $status ?? $verdictsForTheLoop->of($round)->status, OwnerFindings::None);

        if (HeadStatus::Pending === $status) {
            $this->recordTheAskAtTheGreenHead($fixture, $roundId);
        }
    }

    // At the head the recorded listing holds for #8, so the owner findings it publishes are open at the pull request's current head.
    private function ownerRoundAtTheGreenHead(RoundFixture $fixture, HeadStatus $published): void
    {
        $roundId = $fixture->startAtHead(self::GREEN_PULL, self::GREEN);
        $this->judge($fixture);
        $rounds = $fixture->transactions();
        $rounds->recordPublication($rounds->stored($roundId), $published, OwnerFindings::Open);
    }

    private function pages(): LedgerReviewPages
    {
        $pages = self::getContainer()->get(LedgerReviewPages::class);
        self::assertInstanceOf(LedgerReviewPages::class, $pages);

        return $pages;
    }

    /**
     * @return array<mixed>
     */
    private function statusOf(string $project): array
    {
        $status = new CommandTester(new Application(self::bootKernel())->find('intakt:status'));
        $status->execute([]);
        $document = json_decode($status->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        $projects = is_array($document['projects'] ?? null) ? $document['projects'] : [];
        $named = array_find($projects, static fn (mixed $one): bool => is_array($one) && $project === ($one['name'] ?? null));
        self::assertIsArray($named);

        return $named;
    }

    private function recordedEvents(): string
    {
        $tester = new CommandTester(new Application(self::bootKernel())->find('intakt:ledger:events'));
        $tester->execute([]);

        return $tester->getDisplay();
    }

    private function firstAnswerLike(string $pattern): ?int
    {
        return array_find_key($this->answered, static fn (string $answer): bool => 1 === preg_match($pattern, $answer));
    }

    private function reads(MockClock $clock): GitHubWatchReads
    {
        $http = new MockHttpClient(fn (string $method, string $url): ResponseInterface => $this->answer($url), 'https://api.github.com');
        $identity = new RecordedInstallation($clock, 'installation-secret')->client();
        $jwt = new AppJwt('12345', AppKey::generate()->private, $clock);
        $tokens = new InstallationTokens(new InstallationTokenMinter($jwt, $identity, new NullLogger()), '678', $clock);
        $expected = ExpectedInstallation::fromSettings('contents:write,pull_requests:write,workflows:write', 'acme/widget,acme/gadget');
        $readings = FreshReadings::at($clock);
        $readBack = new InstallationReadBack(new InstallationReader($jwt, $tokens, new GitHubCalls($identity, $readings, $tokens)), $expected, new NullLogger());

        return new GitHubWatchReads(new GitHubCalls($http, $readings, $tokens), new CheckedInstallationTokens($readBack, $tokens), new WatchedRepositories(['alpha' => ['github' => 'acme/widgets']]), new GitHubCiRuns(new GitHubMoments(), $clock), new GitHubMoments(), FreshReadings::reserveOf($readings, $tokens, $clock));
    }

    private function answer(string $url): MockResponse
    {
        $response = $this->responseTo($url);
        $status = $response->getInfo('http_code');
        self::assertIsInt($status);
        $this->answered[] = $status.' '.$url;

        return $response;
    }

    private function responseTo(string $url): MockResponse
    {
        return match (true) {
            1 === preg_match('#/pulls/(\d+)(?:\?|$)#', $url, $pull) => $this->pullOfTheListing((int) $pull[1]),
            str_contains($url, '/actions/workflows/ci.yml/runs?') => new MockResponse($this->fixture($this->mainRuns)),
            1 === preg_match('#/actions/jobs/(\d+)/logs$#', $url, $job) => new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => 'https://logs.example.com/ci_check_job_'.$job[1].'.log']]),
            1 === preg_match('#/actions/runs/(\d+)/attempts/(\d+)/jobs\?#', $url, $attempt) => new MockResponse($this->fixture(sprintf('%s_ci_jobs_%d_%d.json', $this->jobsOf, $attempt[1], $attempt[2]))),
            str_contains($url, '/pulls') && $this->listingUnchanged => new MockResponse('', ['http_code' => 304]),
            str_contains($url, '/pulls') => new MockResponse($this->fixture($this->listing), ['response_headers' => ['ETag' => 'W/"recorded"']]),
            str_contains($url, 'head_sha='.self::PUSHED) => new MockResponse($this->fixture('pull_request_ci_runs_pushed_head.json')),
            str_contains($url, 'head_sha='.self::GREEN) => new MockResponse($this->fixture($this->greenHeadRuns)),
            str_contains($url, '/actions/runs') => new MockResponse($this->fixture($this->firstHeadRuns)),
            default => new MockResponse($this->fixture('suites_none.json')),
        };
    }

    private function closedStop(): ClosedPullRequestStop
    {
        return new ClosedPullRequestStop($this->github->pullRequestStates(), $this->startLog);
    }

    private function panel(): Panel
    {
        return new Panel([new PanelReviewer(new ReviewerRole('core', 'Review the change.'), new ReviewerModel(Tier::Strong, Provider::Anthropic), 10)], QuorumPolicy::All);
    }

    // The real author check over the App-authored answer, with the activity and permission answers recorded for `acme/widget`, because the listing's fixtures name `acme/widgets`.
    private function authors(): AuthorTrust
    {
        if (!$this->appAuthored) {
            $authors = self::createStub(AuthorTrust::class);
            $authors->method('isAuthorTrusted')->willReturn(true);

            return $authors;
        }

        $recorded = new RecordedTrust(TrustChecks::clock());
        $recorded->recordActivity($this->branchActivity);
        $identity = $recorded->client();
        $http = new MockHttpClient(fn (string $method, string $url, array $options): ResponseInterface => 1 === preg_match('~/pulls/[78]$~', $url)
            ? $this->answer($url)
            : $identity->request($method, str_replace('/repos/acme/widgets/', '/repos/acme/widget/', $url), $options), 'https://api.github.com');
        $wiring = TrustChecks::wiring($http);

        return new GitHubAuthorTrust(new TrustAnswers($wiring->calls), $wiring->tokens, $wiring->check, new NullLogger());
    }

    // The real title read over the same recorded answers, so the queued task holds the title GitHub returned for the watcher's project and change.
    private function changeReads(MockClock $clock): GitHubChangeReads
    {
        $http = new MockHttpClient(fn (string $method, string $url): ResponseInterface => $this->answer($url), 'https://api.github.com');
        $identity = new RecordedInstallation($clock, 'installation-secret')->client();
        $jwt = new AppJwt('12345', AppKey::generate()->private, $clock);
        $tokens = new InstallationTokens(new InstallationTokenMinter($jwt, $identity, new NullLogger()), '678', $clock);
        $expected = ExpectedInstallation::fromSettings('contents:write,pull_requests:write,workflows:write', 'acme/widget,acme/gadget');
        $readings = FreshReadings::at($clock);
        $readBack = new InstallationReadBack(new InstallationReader($jwt, $tokens, new GitHubCalls($identity, $readings, $tokens)), $expected, new NullLogger());
        $trust = TrustChecks::wiring(new RecordedTrust(TrustChecks::clock())->client())->check;

        return new GitHubChangeReads(new PullRequestReads(new GitHubCalls($http, $readings, $tokens), new CheckedInstallationTokens($readBack, $tokens), new NextLinks()), $trust, new NullLogger());
    }

    // Both #7 and #8 are recorded, because a tick that queues #7's round reconciles its labels too; Intakt's own identity comes from the answers recorded for `acme/widget`, because the listing's fixtures name `acme/widgets`.
    private function statusLabels(): GitHubStatusLabels
    {
        $identity = new RecordedTrust(TrustChecks::clock())->client();
        $pulls = [$this->status, new RecordedStatusOfPullRequest('/repos/acme/widgets/issues/7', RecordedTrust::OWN_IDENTITY)];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use ($pulls, $identity): ResponseInterface {
            $path = (string) parse_url($url, PHP_URL_PATH);
            $pull = array_find($pulls, static fn (RecordedStatusOfPullRequest $pull): bool => $pull->answers($path));

            return $pull instanceof RecordedStatusOfPullRequest
                ? $pull->answer($method, $path, is_string($options['body'] ?? null) ? $options['body'] : '')
                : $identity->request($method, str_replace('/repos/acme/widgets/', '/repos/acme/widget/', $url), $options);
        }, 'https://api.github.com');
        $wiring = TrustChecks::wiring($http);
        $repositories = new WatchedRepositories(['alpha' => ['github' => 'acme/widgets']]);

        return new GitHubStatusLabels(new GitHubStatusReads($wiring->calls, $wiring->tokens), $repositories, $wiring->identities, new GitHubIssueComments($wiring->calls, $wiring->tokens, $repositories, '12345'), new GitHubLabelWrites($wiring->calls, $wiring->tokens));
    }

    // The real reader too, so the issue's text comes from a job log in the format GitHub serves.
    private function checkTestReports(MockClock $clock): GitHubCheckTestReports
    {
        $identity = new RecordedInstallation($clock, 'installation-secret')->client();
        $jwt = new AppJwt('12345', AppKey::generate()->private, $clock);
        $tokens = new InstallationTokens(new InstallationTokenMinter($jwt, $identity, new NullLogger()), '678', $clock);
        $readings = FreshReadings::at($clock);
        $readBack = new InstallationReadBack(new InstallationReader($jwt, $tokens, new GitHubCalls($identity, $readings, $tokens)), ExpectedInstallation::fromSettings('contents:write,pull_requests:write,workflows:write', 'acme/widget,acme/gadget'), new NullLogger());
        $checked = new CheckedInstallationTokens($readBack, $tokens);
        $calls = new GitHubCalls(new MockHttpClient(fn (string $method, string $url): ResponseInterface => $this->answer($url), 'https://api.github.com'), $readings, $tokens);
        $logs = new GitHubJobLogs($calls, $checked, new MockHttpClient(fn (string $method, string $url): MockResponse => new MockResponse($this->fixture(basename($url)))));
        $redactor = self::getContainer()->get(Redactor::class);
        self::assertInstanceOf(Redactor::class, $redactor);

        return new GitHubCheckTestReports(new GitHubCiJobs(new PartIssueCalls($calls, $checked, new NextLinks()), new GitHubMoments()), $logs, new TestsGateLine(new LogStamps(new GitHubMoments()), $redactor), new WatchedRepositories(['alpha' => ['github' => 'acme/widgets']]));
    }

    // The real reader over the same recorded answers, so the tick lists main's runs and reads their jobs as it does against GitHub.
    private function mainCheckDurations(MockClock $clock): GitHubMainCheckDurations
    {
        $http = new MockHttpClient(fn (string $method, string $url): ResponseInterface => $this->answer($url), 'https://api.github.com');
        $identity = new RecordedInstallation($clock, 'installation-secret')->client();
        $jwt = new AppJwt('12345', AppKey::generate()->private, $clock);
        $tokens = new InstallationTokens(new InstallationTokenMinter($jwt, $identity, new NullLogger()), '678', $clock);
        $expected = ExpectedInstallation::fromSettings('contents:write,pull_requests:write,workflows:write', 'acme/widget,acme/gadget');
        $readings = FreshReadings::at($clock);
        $readBack = new InstallationReadBack(new InstallationReader($jwt, $tokens, new GitHubCalls($identity, $readings, $tokens)), $expected, new NullLogger());
        $calls = new PartIssueCalls(new GitHubCalls($http, $readings, $tokens), new CheckedInstallationTokens($readBack, $tokens), new NextLinks());

        return new GitHubMainCheckDurations(new GitHubCiJobs($calls, new GitHubMoments()), new WatchedRepositories(['alpha' => ['github' => 'acme/widgets']]), new GitHubMoments(), FreshReadings::reserveOf($readings, $tokens, $clock));
    }

    private function recordedMirror(RoundFixture $fixture): RoundStatusMirror
    {
        return new RoundStatusMirror($fixture->latestStatus(), new LockFactory(new InMemoryStore()), new NullLogger(), $this->statusLabels());
    }

    private function judgedRound(RoundFixture $fixture): string
    {
        $roundId = $fixture->startFor(self::GREEN_PULL, $fixture->bus, 2);
        $this->judge($fixture);

        return $roundId;
    }

    // As the publisher writes it, for the head the recorded listing holds for #8, because a pending publication waits on the owner only while the ledger holds the ask for the listed head.
    private function recordTheAskAtTheGreenHead(RoundFixture $fixture, string $roundId): void
    {
        $fixture->askTheOwnerAt(self::GREEN_PULL, self::GREEN, $roundId);
    }

    // Pending, as an owner ask publishes it, because only a round published so waits on the owner.
    private function protectedRoundAtTheGreenHead(RoundFixture $fixture): void
    {
        $roundId = $fixture->startAtHead(self::GREEN_PULL, self::GREEN);
        $this->judge($fixture);
        $rounds = $fixture->transactions();
        $rounds->recordPublication($rounds->stored($roundId), HeadStatus::Pending, OwnerFindings::None);
        $this->recordTheAskAtTheGreenHead($fixture, $roundId);
    }

    private function judge(RoundFixture $fixture): void
    {
        $vendor = new VerdictPerRole([]);
        foreach ($fixture->bus->messages as $message) {
            $fixture->deliver($message, $vendor);
        }
        foreach ($fixture->judgings() as $judging) {
            $fixture->judge($vendor)($judging);
        }
    }

    private function publicationHandler(RoundFixture $fixture): PublishVerdictHandler
    {
        $handed = new HandedOverChanges($fixture->ledger());
        $protected = self::createStub(ProtectedHeads::class);
        $protected->method('of')->willReturn(ProtectedChanges::touching(new Paths()));
        $locks = new LockFactory(new InMemoryStore());
        $mirror = $this->recordedMirror($fixture);
        $verdicts = new VerdictForTheLoop(new StoredVerdicts(self::getContainer()->get('serializer.stored')), $fixture->findingStore(), new RoundLedgerReading($fixture->ledger(), $fixture->ledgerPayloads(), new ConfiguredPrices([])), new ChangeDecision());

        return new PublishVerdictHandler($fixture->transactions(), new PublishedReviews(new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']), $handed), $verdicts, new ReadinessWorld()->asks($fixture, $protected), $this->github->forge(), new ChangePublications($locks), $mirror, new NullLogger(), new EventDispatcher(), new ListedHeads($this->entities));
    }

    // From the listing's fixture, so the confirming read sees what the tick listed.
    private function pullOfTheListing(int $number): MockResponse
    {
        $listed = json_decode($this->fixture('pulls_open.json'), true, flags: JSON_THROW_ON_ERROR);
        $titled = json_decode($this->fixture($this->appAuthored ? 'pull_titled_by_app_writer.json' : 'pull_titled.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($listed);
        self::assertIsArray($titled);
        $pull = array_find($listed, static fn (mixed $one): bool => is_array($one) && $number === ($one['number'] ?? null));

        return is_array($pull) ? new MockResponse((string) json_encode($titled + $pull)) : new MockResponse('{}', ['http_code' => 404]);
    }

    // The tick's one queued start through the real round-start handler and the configured review, at a head of the checkout, because the recorded head is no commit of any repository; the task travels unchanged.
    /**
     * @param list<StartReviewAtHead> $started
     */
    private function startRoundOf(array $started, string $head, ?ChangeReviews $reviews = null): QueuedRound
    {
        self::assertCount(1, $started);
        $reviews ??= self::getContainer()->get(ChangeReviews::class);
        self::assertInstanceOf(ChangeReviews::class, $reviews);
        $panels = self::createStub(Panels::class);
        $panels->method('panelForChange')->willReturn($this->panel());

        // Only the head is replaced, so the start reads the pull request again exactly when the watcher's command asks it to.
        return new StartReviewAtHeadHandler($this->closedStop(), new LocalChangeReview($panels, $reviews))(new StartReviewAtHead($started[0]->start, new CommitId($head), $started[0]->readOpen));
    }

    private function fixture(string $name): string
    {
        $content = file_get_contents(__DIR__.'/Fixtures/'.$name);

        return false === $content ? throw new LogicException('Missing fixture '.$name) : $content;
    }
}
