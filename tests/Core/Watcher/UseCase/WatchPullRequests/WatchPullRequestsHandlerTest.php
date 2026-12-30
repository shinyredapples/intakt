<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Driver\PDO\Exception;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Error;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Budget\Contract\InstallWideFailures;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Domain\FullDisk;
use Intakt\Core\Budget\Domain\ItemFailureRecord;
use Intakt\Core\Budget\Domain\SharedHoldRecord;
use Intakt\Core\Budget\Infrastructure\DoctrineHolds;
use Intakt\Core\Budget\Infrastructure\DoctrineInstallWideFailures;
use Intakt\Core\Build\Contract\IssueOfChange;
use Intakt\Core\Build\Contract\PullRequestHead;
use Intakt\Core\Build\Contract\ReworkHolds;
use Intakt\Core\Build\Domain\HoldReason;
use Intakt\Core\Build\UseCase\ReworkPullRequest\HeldHeads;
use Intakt\Core\Build\UseCase\ReworkPullRequest\MainHead;
use Intakt\Core\Build\UseCase\ReworkPullRequest\ReworkRequest;
use Intakt\Core\Build\UseCase\ReworkPullRequest\ReworkRuns;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Job\Contract\JobImages;
use Intakt\Core\Lanes\Contract\AdmittedBy;
use Intakt\Core\Lanes\Contract\AdmittedReviewHead;
use Intakt\Core\Lanes\Contract\ClosedChangeCleanup;
use Intakt\Core\Lanes\Contract\PushedHeadScreening;
use Intakt\Core\Lanes\Contract\PushedHeadSizing;
use Intakt\Core\Lanes\Contract\ReviewLaneAdmission;
use Intakt\Core\Lanes\Contract\ReviewLaneQueue;
use Intakt\Core\Lanes\Domain\AdmittedHead;
use Intakt\Core\Lanes\Domain\HeadLook;
use Intakt\Core\Lanes\Domain\LookedHead;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\ReviewAdmission;
use Intakt\Core\Lanes\Domain\ReviewCap;
use Intakt\Core\Lanes\Domain\ReviewLaneChoice;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ClosedChangeHeads;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\AdmitToReviewLane\AdmitToReviewLane;
use Intakt\Core\Lanes\UseCase\AdmitToReviewLane\ReviewCycles;
use Intakt\Core\Lanes\UseCase\ForgetClosedHeads\ForgetClosedHeads;
use Intakt\Core\Lanes\UseCase\HandleMissedCiStart\HandleMissedCiStart;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\ConflictingFiles;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\LookAtQueuedHead;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\SendBackRedCi;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\TakeConflictPath;
use Intakt\Core\Lanes\UseCase\QueuePushedHead\QueuePushedHead;
use Intakt\Core\Lanes\UseCase\QueuePushedHead\SizePushedHead;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Ledger\Domain\EventRecord;
use Intakt\Core\Ledger\Infrastructure\DoctrineLedger;
use Intakt\Core\Ledger\Infrastructure\UtcDateTimeImmutableType;
use Intakt\Core\Maintainer\Contract\MainAudits;
use Intakt\Core\Merge\Contract\LandingNotChanged;
use Intakt\Core\Merge\Contract\LandingQueue;
use Intakt\Core\Merge\Contract\LandingRelease;
use Intakt\Core\Merge\Contract\MergeLeftUnlanded;
use Intakt\Core\Merge\Infrastructure\LandingJobLocks;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Core\Merge\Infrastructure\LandingTurns;
use Intakt\Core\Merge\UseCase\HandReadyHead\HandReadyHead;
use Intakt\Core\Outage\Contract\Connectivity;
use Intakt\Core\Outage\Contract\Reachability;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Review\Contract\BootAt;
use Intakt\Core\Review\Contract\BootHarness;
use Intakt\Core\Review\Contract\BootHarnessAtMain;
use Intakt\Core\Review\Contract\BootOutcome;
use Intakt\Core\Review\Contract\ChangeRequests;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\EarlyOwnerAskRecovery;
use Intakt\Core\Review\Contract\HeadVerdict;
use Intakt\Core\Review\Contract\Labels;
use Intakt\Core\Review\Contract\LatestRoundStatus;
use Intakt\Core\Review\Contract\MainCommit;
use Intakt\Core\Review\Contract\MarkVerdictsStale;
use Intakt\Core\Review\Contract\Panel;
use Intakt\Core\Review\Contract\PanelReviewer;
use Intakt\Core\Review\Contract\PublicationHolds;
use Intakt\Core\Review\Contract\QuorumPolicy;
use Intakt\Core\Review\Contract\RequestedRound;
use Intakt\Core\Review\Contract\ReviewerModel;
use Intakt\Core\Review\Contract\ReviewerRole;
use Intakt\Core\Review\Contract\ReviewRetries;
use Intakt\Core\Review\Contract\ReviewSizeLimits;
use Intakt\Core\Review\Contract\ReviewStatus;
use Intakt\Core\Review\Contract\ReviewTerms;
use Intakt\Core\Review\Contract\StartReview;
use Intakt\Core\Review\Contract\StartReviewAtHead;
use Intakt\Core\Review\Contract\VerdictIdentity;
use Intakt\Core\Review\Contract\WithdrawalCause;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Core\Review\Infrastructure\StoredLatestRoundStatus;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Core\Watcher\Contract\HeadPendingCause;
use Intakt\Core\Watcher\Contract\LastRead;
use Intakt\Core\Watcher\Contract\ListedHeads;
use Intakt\Core\Watcher\Contract\PublishedReviews;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Core\Watcher\Domain\AdmissionDecision;
use Intakt\Core\Watcher\Domain\BootKey;
use Intakt\Core\Watcher\Domain\BootRecord;
use Intakt\Core\Watcher\Domain\FailedBoot;
use Intakt\Core\Watcher\Domain\HeadAdmission;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Core\Watcher\Domain\HeadFailure;
use Intakt\Core\Watcher\Domain\PendingHead;
use Intakt\Core\Watcher\Domain\StartedRound;
use Intakt\Core\Watcher\Domain\WatchedTaskText;
use Intakt\Core\Watcher\Infrastructure\HeadCiObservations;
use Intakt\Core\Watcher\Infrastructure\ReviewSlots;
use Intakt\Core\Watcher\UseCase\AdmitHeads\AdmitHeads;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\FindChangedPullRequests;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\SeenListings;
use Intakt\Core\Watcher\UseCase\ReviewUnlandedMerge\ReviewUnlandedMergeHandler;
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
use Intakt\Core\Watcher\UseCase\WatchPullRequests\PullRequestAttempt;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\PullRequestChecks;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\RoundStarts;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SettleHead;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SettleHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowCheckDetails;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowCheckIssue;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowCheckLedger;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowMainChecks;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowPullRequestChecks;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StaleReviewAdmission;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StaleVerdicts;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StartedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StatusMirrors;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\VerdictsWithdrawalRefused;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchedProject;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchedProjects;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherEventNotRecorded;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchPullRequests;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchPullRequestsHandler;
use Intakt\Plugin\Forge\Contract\AuthorTrust;
use Intakt\Plugin\Forge\Contract\ChangeAuthorship;
use Intakt\Plugin\Forge\Contract\ChangedFilesBetween;
use Intakt\Plugin\Forge\Contract\ChangeHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeLabels;
use Intakt\Plugin\Forge\Contract\ChangeText;
use Intakt\Plugin\Forge\Contract\ChangeTexts;
use Intakt\Plugin\Forge\Contract\CheckTestReports;
use Intakt\Plugin\Forge\Contract\CiStartNudges;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\ClosedPullRequestStop;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Intakt\Plugin\Forge\Contract\ForgeBranch;
use Intakt\Plugin\Forge\Contract\ForgeBranches;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Intakt\Plugin\Forge\Contract\HeadConflicts;
use Intakt\Plugin\Forge\Contract\HeadMove;
use Intakt\Plugin\Forge\Contract\HeadMoveKind;
use Intakt\Plugin\Forge\Contract\HeadNotFetched;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\MainCheckAlerts;
use Intakt\Plugin\Forge\Contract\MainCheckDuration;
use Intakt\Plugin\Forge\Contract\MainCheckDurations;
use Intakt\Plugin\Forge\Contract\MainCiRun;
use Intakt\Plugin\Forge\Contract\OpenFindingsWrites;
use Intakt\Plugin\Forge\Contract\ProjectForgeBranches;
use Intakt\Plugin\Forge\Contract\PullRequestStates;
use Intakt\Plugin\Forge\Contract\RoundStatusLabel;
use Intakt\Plugin\Forge\Contract\RoundStatusMirror;
use Intakt\Plugin\GitHubForge\Contract\TaskComments;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Budget\GuardOverTheNetwork;
use Intakt\Tests\Core\Job\ReadyReviewProxy;
use Intakt\Tests\Core\Lanes\UseCase\AdmitToReviewLane\QueuedCycleHandOvers;
use Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead\NoBlockerDetection;
use Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead\NoMainToHold;
use Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead\NoTransientRetries;
use Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead\UncountedFailedJobs;
use Intakt\Tests\Core\Lanes\UseCase\QueuePushedHead\QueuedSizeHandOvers;
use Intakt\Tests\Core\Lanes\WithinTheSizeLimit;
use Intakt\Tests\Core\Merge\LedgerLandingOrder;
use Intakt\Tests\Core\Merge\NothingLands;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Core\Watcher\Infrastructure\DeployAdmission;
use Intakt\Tests\Core\Watcher\Infrastructure\StalledRounds;
use Intakt\Tests\Core\Watcher\UseCase\AdmitHeads\RecordedChecks;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordedForge;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordingLogger;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\FlippableOutageStatus;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\ScriptedConnectivity;
use Intakt\Tests\Support\StoredSerializerFactory;
use LogicException;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\Stub;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\Exception\LockReleasingException;
use Symfony\Component\Lock\Exception\LockStorageException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;

#[Group('persistence')]
#[CoversClass(WatchPullRequestsHandler::class)]
#[CoversClass(ChangedHeads::class)]
#[CoversClass(LookAtHeads::class)]
#[CoversClass(HeadLocks::class)]
#[CoversClass(HeadDecisions::class)]
#[CoversClass(SettleHeads::class)]
#[CoversClass(SettleHead::class)]
#[CoversClass(HeadsWithoutRound::class)]
#[CoversClass(CancelledHeadStatus::class)]
#[CoversClass(HeadBackOff::class)]
#[CoversClass(FailedHeads::class)]
#[CoversClass(HeadFailure::class)]
#[CoversClass(PendingHeads::class)]
#[CoversClass(PendingHead::class)]
#[CoversClass(StartedRounds::class)]
#[CoversClass(StartedRound::class)]
#[CoversClass(RoundStarts::class)]
#[CoversClass(StaleReviewAdmission::class)]
#[CoversClass(StaleVerdicts::class)]
#[CoversClass(VerdictsWithdrawalRefused::class)]
#[CoversClass(WatcherLedger::class)]
#[CoversClass(MainChecks::class)]
#[UsesClass(SlowMainChecks::class)]
#[CoversClass(PullRequestChecks::class)]
#[CoversClass(PullRequestAttempt::class)]
#[CoversClass(ChangesHandedToIntakt::class)]
#[CoversClass(WatchedProjects::class)]
#[CoversClass(WatchedProject::class)]
#[CoversClass(WatchedTaskText::class)]
#[CoversClass(StatusMirrors::class)]
#[UsesClass(RoundStatusMirror::class)]
#[UsesClass(RoundStatusLabel::class)]
#[UsesClass(StoredLatestRoundStatus::class)]
#[UsesClass(WatchPullRequests::class)]
#[UsesClass(DoctrineInstallWideFailures::class)]
#[UsesClass(ItemFailureRecord::class)]
#[UsesClass(FullDisk::class)]
#[UsesClass(DoctrineHolds::class)]
#[UsesClass(SharedHoldRecord::class)]
#[UsesClass(SharedHold::class)]
#[UsesClass(FindChangedPullRequests::class)]
#[UsesClass(SeenListings::class)]
#[UsesClass(AdmitHeads::class)]
#[UsesClass(HeadCiObservations::class)]
#[UsesClass(AdmissionDecision::class)]
#[UsesClass(HeadDecision::class)]
#[UsesClass(BootGate::class)]
#[UsesClass(BootResults::class)]
#[UsesClass(BootKey::class)]
#[UsesClass(BootRecord::class)]
#[UsesClass(FailedBoot::class)]
#[UsesClass(BootAt::class)]
#[UsesClass(BootHarness::class)]
#[UsesClass(BootHarnessAtMain::class)]
#[UsesClass(BootOutcome::class)]
#[UsesClass(MainCommit::class)]
#[UsesClass(MarkVerdictsStale::class)]
#[UsesClass(Labels::class)]
#[UsesClass(DoctrineLedger::class)]
#[UsesClass(RecordedEvent::class)]
#[UsesClass(RecordedEvents::class)]
#[UsesClass(EventRecord::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(UtcDateTimeImmutableType::class)]
#[UsesClass(QueuePushedHead::class)]
#[UsesClass(LandingNotChanged::class)]
#[UsesClass(ClosedChangeHeads::class)]
#[UsesClass(ForgetClosedHeads::class)]
#[UsesClass(PushedHead::class)]
#[UsesClass(ReviewLaneHeads::class)]
#[UsesClass(ReviewLaneHead::class)]
#[UsesClass(AdmitToReviewLane::class)]
#[UsesClass(ReviewCycles::class)]
#[UsesClass(LookAtQueuedHead::class)]
#[UsesClass(SendBackRedCi::class)]
#[UsesClass(ReviewAdmission::class)]
#[UsesClass(ReviewCap::class)]
#[UsesClass(ReviewLaneChoice::class)]
#[UsesClass(LookedHead::class)]
#[UsesClass(HeadLook::class)]
#[UsesClass(ReviewSlots::class)]
#[UsesClass(HeldHeads::class)]
#[UsesClass(MainHead::class)]
#[UsesClass(ReworkRequest::class)]
#[UsesClass(PullRequestHead::class)]
#[UsesClass(ReworkRuns::class)]
final class WatchPullRequestsHandlerTest extends KernelTestCase
{
    private const string PENDING = 'a';
    private const string GREEN = 'b';
    private const string RED = 'c';
    private const string NEXT_GREEN = 'e';
    // Not the shipped default, so a test passes only when the configured number is the one applied.
    private const int CYCLE_LIMIT = 3;
    private const string BASE = 'f';
    private const string MAIN = '1';
    private const string MOVED_MAIN = '2';
    // No recording, so reading its CI fails on every try.
    private const string UNREADABLE = 'd';

    private EntityManagerInterface $entities;
    private RecordedForge $listing;
    private RecordedChecks $checks;
    private LaneReadsOfRecordedChecks $laneReads;
    private RecordingCommandBus $commands;
    private InMemoryLedger $ledger;
    private MockClock $clock;
    private FlippableOutageStatus $network;
    // Apart from the start gate's network, because a test turns one and keeps the other.
    private ScriptedConnectivity $connectivity;
    private StandingQueryBus $queries;
    private BeforeChangeLockStore $locks;
    private RecordingLogger $logger;
    private WatchPullRequestsHandler $handler;
    private bool $authorTrusted = true;
    private bool $trustCheckDown = false;
    private Labels $steering;
    private string $title = 'feat: add the thing';
    private string $description = 'The body.';
    private int $titleReads = 0;
    private ?ChangeTexts $titleReader = null;
    // Read from its own ledger, because the in-memory one reads nothing back.
    private ?Ledger $openings = null;
    private ?ChangeAuthorship $authorship = null;
    private RecordedStatusLabels $statusLabels;
    private RecordedOwnerApprovals $ownerApprovals;
    private LatestRoundStatus $latest;
    private ReviewStatus $roundStatus = ReviewStatus::InReview;
    /** @var list<string> */
    private array $unreadableRounds = [];

    private ?ReviewLaneQueue $reviewLane = null;
    // Only the round start's re-queue, so a test can force a listing's write right before it.
    private ?ReviewLaneQueue $requeue = null;
    private ?ReviewLaneAdmission $admission = null;
    private RecordingReviewCycleRecovery $recovery;
    private RecordingSizeHandOverRecovery $sizeRecovery;
    private RecordingBootHandOverRecovery $bootRecovery;

    private RecordingVerdictPublicationRecovery $publication;
    private RecordingReviewRoundRecovery $roundRecovery;
    // Read on every count, so a test can publish a request for changes between the admission and the round start.
    private int $completedCycles = 0;
    // Only the watcher's own CI read, so a test can force a listing's close right after it.
    private ?HeadChecks $watcherChecks = null;
    private ?ClosedChangeCleanup $closedHeads = null;
    // Enough for every round a test starts, unless the test is about a full lane.
    private int $reviewSlots = 10;
    // Read on every look, so a test can clear the conflict between two ticks.
    private bool $conflictsWithMain = false;
    // The rounds a test lets stall at their wait ceiling, because the recorded starts carry ids without a start time.
    private StalledRounds $stalledRounds;
    private RecordingForgeWrites $forgeWrites;
    // A project whose heads get Intakt's status, unless a test is about one that gets none.
    private string $mode = 'reviewer-for-loop';
    // None by default, because most tests count every line a tick writes.
    private MainCheckDurations $mainCheckDurations;

    private ?LockFactory $mainCheckLocks = null;

    private ?ReworkHolds $reworkHolds = null;
    private PushedHeadSizing $sizing;

    private ?MainAudits $mainAudits = null;

    // The commit main's branch reads at, so a test moves main between ticks.
    private string $mainCommit = self::MAIN;

    public function testANewHeadWithPendingCiStartsNoRound(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame([], $this->commands->started);
        self::assertSame([LedgerEventKind::HeadPending], $this->ledger->kinds());
    }

    public function testAPushedHeadWithPendingCiGoesBackToTheReviewLaneQueueWithALookAgainTimeWhileTheSlotAndTheLaneLockStayFree(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->tick();

        $taken = $this->admitToTheReviewLane();

        $queued = $this->queuedInTheReviewLane('1');
        self::assertSame([[], str_repeat(self::PENDING, 40), '10:01:00', '10:00:00'], [$taken, $queued->head, $queued->lookAgainAt->format('H:i:s'), $queued->pendingSince?->format('H:i:s')]);
        self::assertSame([], $this->commands->started, 'The pending head takes no review slot.');
        $lane = self::getContainer()->get(LockFactory::class)->createLock(AdmitToReviewLane::LANE_LOCK);
        self::assertTrue($lane->acquire(false), 'The pending head leaves the lane lock free.');
        $lane->release();
    }

    public function testAPendingPushStartsNoRoundInItsTickAndLeavesTheReviewSlotAndTheLaneLockFree(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));

        $this->tick();

        $queued = $this->queuedInTheReviewLane('1');
        self::assertSame([str_repeat(self::PENDING, 40), '10:01:00', '10:00:00'], [$queued->head, $queued->lookAgainAt->format('H:i:s'), $queued->pendingSince?->format('H:i:s')]);
        self::assertSame([str_repeat(self::PENDING, 40)], $this->laneReads->asked, 'The tick\'s own admission looked at the head.');
        self::assertSame([], $this->commands->started, 'The pending head takes no review slot.');
        $lane = self::getContainer()->get(LockFactory::class)->createLock(AdmitToReviewLane::LANE_LOCK);
        self::assertTrue($lane->acquire(false), 'The pending head leaves the lane lock free.');
        $lane->release();
    }

    public function testTheLatestPushedHeadOfAChangeReplacesTheOneQueuedBeforeInTheReviewLane(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->tick();
        $this->clock->sleep(60);
        $this->listing->opens('alpha', RecordedForge::change('1', self::RED, '2026-11-02T10:00:30Z'));

        $this->tick();

        self::assertSame([str_repeat(self::RED, 40)], $this->entities->getConnection()->fetchFirstColumn("SELECT head FROM review_lane_head WHERE project = 'alpha' AND change_id = '1'"));
        self::assertSame('10:01:00', $this->queuedInTheReviewLane('1')->lookAgainAt->format('H:i:s'));
    }

    public function testTheNextTickQueuesTheLatestHeadAgainAfterTheReviewLaneCouldNotTakeIt(): void
    {
        $connection = $this->entities->getConnection();
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->tick();
        $this->rejectReviewLaneWrites();
        $this->listing->opens('alpha', RecordedForge::change('1', self::RED, '2026-11-02T10:00:30Z'));
        $this->tick();
        $connection->executeStatement('DROP TRIGGER reject_queue');

        $this->tick();

        self::assertSame([str_repeat(self::RED, 40)], $connection->fetchFirstColumn("SELECT head FROM review_lane_head WHERE project = 'alpha' AND change_id = '1'"));
    }

    public function testTheNextTickQueuesTheLatestHeadAfterAnInterruptionBetweenTheListingAndTheQueueWrite(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->tick();
        $stop = new Error('interrupted at the hand-off');
        $queue = self::createStub(ReviewLaneQueue::class);
        $queue->method('queue')->willThrowException($stop);
        $this->reviewLane = $queue;
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('1', self::RED, '2026-11-02T10:00:30Z'));

        try {
            $this->tick();
            self::fail('The interruption must reach the caller.');
        } catch (Error $failure) {
            self::assertSame($stop, $failure);
        }

        $this->reviewLane = null;
        $this->handler = $this->handler();
        $this->tick();

        self::assertSame([str_repeat(self::RED, 40)], $this->entities->getConnection()->fetchFirstColumn("SELECT head FROM review_lane_head WHERE project = 'alpha' AND change_id = '1'"));
    }

    public function testAPushBackToTheLastAcknowledgedHeadIsQueuedAfterAnInterruptionLeftTheNewerHeadInTheReviewLane(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->tick();
        $lane = $this->pushedHeads();
        $queue = self::createStub(ReviewLaneQueue::class);
        $queue->method('queue')->willReturnCallback(static function (string $project, ChangeId $change, CommitId $head) use ($lane): void {
            $lane->queue($project, $change, $head);

            throw new Error('interrupted after the queue write');
        });
        $this->reviewLane = $queue;
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('1', self::RED, '2026-11-02T10:00:30Z'));

        try {
            $this->tick();
            self::fail('The interruption must reach the caller.');
        } catch (Error $failure) {
            self::assertSame('interrupted after the queue write', $failure->getMessage());
        }

        $this->reviewLane = null;
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T10:01:00Z'));
        $this->tick();

        self::assertSame([str_repeat(self::PENDING, 40)], $this->entities->getConnection()->fetchFirstColumn("SELECT head FROM review_lane_head WHERE project = 'alpha' AND change_id = '1'"));
    }

    public function testAHeadWhoseLandingReleaseFailedStaysUnqueuedAndTheHeadsAfterItAreStillQueued(): void
    {
        $lane = $this->pushedHeads();
        $byChange = [
            '1' => static fn (string $project): never => throw LandingNotChanged::of($project, new RuntimeException('the ledger is full')),
            '2' => $lane->queue(...),
        ];
        $queue = self::createStub(ReviewLaneQueue::class);
        $queue->method('queue')->willReturnCallback(static fn (string $project, ChangeId $change, CommitId $head) => $byChange[$change->value]($project, $change, $head));
        $this->reviewLane = $queue;
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'), RecordedForge::change('2', self::PENDING, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame(['2'], $this->entities->getConnection()->fetchFirstColumn("SELECT change_id FROM review_lane_head WHERE project = 'alpha'"));
    }

    public function testAFailedQueueWriteLeavesTheOpenPullRequestToTheStatusPass(): void
    {
        $this->startRoundOnGreenHead();
        $this->roundStatus = ReviewStatus::WaitingOnYou;
        $this->rejectReviewLaneWrites();
        $this->listing->opens('alpha', RecordedForge::change('7', self::PENDING, '2026-11-02T10:00:30Z'));

        $this->tick();

        self::assertSame(['status:waiting-on-you'], $this->statusLabels->on('7'));
    }

    public function testARefusedAcknowledgementOfOneHeadIsLoggedAndTheHeadsAfterItAreStillQueued(): void
    {
        $connection = $this->entities->getConnection();

        if (!$connection->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('The trigger that refuses the acknowledgement is written in SQLite.');
        }

        $connection->executeStatement("CREATE TRIGGER reject_ack BEFORE UPDATE OF queued_head ON watcher_seen_change WHEN NEW.queued_head IS NOT NULL AND NEW.change_ref = '1' BEGIN SELECT RAISE(ABORT, 'acknowledgement refused'); END");
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'), RecordedForge::change('2', self::PENDING, '2026-11-02T09:00:00Z'));

        $this->tick();
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'), RecordedForge::change('2', self::RED, '2026-11-02T10:00:30Z'));
        $this->tick();

        self::assertSame(['1', '2'], $connection->fetchFirstColumn("SELECT change_id FROM review_lane_head WHERE project = 'alpha' ORDER BY change_id"));
        self::assertSame(str_repeat(self::RED, 40), $connection->fetchOne("SELECT head FROM review_lane_head WHERE project = 'alpha' AND change_id = '2'"));
        self::assertSame([null, str_repeat(self::RED, 40)], $connection->fetchFirstColumn("SELECT queued_head FROM watcher_seen_change WHERE project = 'alpha' ORDER BY change_ref"), 'Only the refused acknowledgement is missing.');
        self::assertIsArray(array_find($this->logger->logged, static fn (array $line): bool => 'Could not record the head the review lane took; a later tick queues it again.' === $line[0] && '1' === ($line[1]['change'] ?? null)));
    }

    public function testAPullRequestWhoseListingMovedWithoutANewHeadIsNotQueuedInTheReviewLaneAgain(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->tick();
        self::assertTrue($this->reviewLaneHeads()->takeForReview($this->queuedInTheReviewLane('1')));
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T10:00:30Z'));

        $this->tick();

        self::assertNull($this->reviewLaneHeads()->queued('alpha', new ChangeId('1')));
    }

    public function testEveryTickReleasesTheReworkHoldsOfItsProjectAlsoWhenTheListingIsUnchanged(): void
    {
        $holds = $this->createMock(ReworkHolds::class);
        $holds->expects($this->exactly(2))->method('releaseWhereMainMoved')->with('alpha');
        $this->reworkHolds = $holds;
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));

        $this->tick();
        $this->tick();
    }

    public function testEveryTickAsksForTheAuditOfItsProjectsMainAlsoWhenTheListingIsUnchanged(): void
    {
        $audits = $this->createMock(MainAudits::class);
        $audits->expects($this->exactly(2))->method('auditWhereItsCiFails')->with('alpha');
        $this->mainAudits = $audits;
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));

        $this->tick();
        $this->tick();
    }

    // A forced order, because the audit can take a minute the heads need not wait for.
    public function testATickAsksForTheAuditOfMainAfterItListedTheHeads(): void
    {
        $listingsBefore = [];
        $audits = self::createStub(MainAudits::class);
        $audits->method('auditWhereItsCiFails')->willReturnCallback(function () use (&$listingsBefore): void {
            $listingsBefore[] = count($this->listing->received);
        });
        $this->mainAudits = $audits;
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame([1], $listingsBefore);
    }

    public function testATickThatFailsOnItsPullRequestsStillAsksForTheAuditOfMain(): void
    {
        $audits = $this->createMock(MainAudits::class);
        $audits->expects($this->once())->method('auditWhereItsCiFails')->with('alpha');
        $this->mainAudits = $audits;
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->publication->failing = ['7'];

        $this->tickFailingWith('The verdict of 7 could not be queued.');
    }

    public function testAnOfflineTickAsksForNoAuditOfMain(): void
    {
        $audits = $this->createMock(MainAudits::class);
        $audits->expects($this->never())->method('auditWhereItsCiFails');
        $this->mainAudits = $audits;
        $this->handler = $this->handler();
        $this->connectivity->answer = Reachability::Offline;

        $this->tick();
    }

    public function testAReviewedHeadHeldForAnOutsideChangeStartsNoFurtherReviewWhileMainStaysPut(): void
    {
        $holds = $this->reviewedGreenHeadHeldForAnOutsideChange();
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T10:05:00Z'));

        $this->tick();
        $this->tick();

        self::assertCount(1, $this->commands->started);
        self::assertTrue($holds->isHeld('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T10:05:00Z')));
        self::assertSame([], [...$this->sqliteLedger()->readOfKind(LedgerEventKind::ReworkHoldReleased)]);
    }

    // Forced order: the hold stands through one tick, then main moves, then two ticks run, so the second tick finds the release already written.
    public function testAMoveOfMainReleasesTheHoldOnceWithoutAnotherReviewOfTheUnchangedHead(): void
    {
        $holds = $this->reviewedGreenHeadHeldForAnOutsideChange();
        $this->tick();
        $this->mainCommit = self::MOVED_MAIN;

        $this->tick();
        $this->tick();

        $releases = [...$this->sqliteLedger()->readOfKind(LedgerEventKind::ReworkHoldReleased)];
        $held = [...$this->sqliteLedger()->readOfKind(LedgerEventKind::ReworkHeld)];
        self::assertCount(1, $releases);
        $release = PayloadFields::of($releases[0]);
        self::assertSame([$held[0]->id->toRfc4122(), str_repeat(self::GREEN, 40), str_repeat(self::MOVED_MAIN, 40), HeldHeads::MERGE_MAIN], [$release->text('hold'), $release->text('head'), $release->text('main'), $release->text('route')]);
        self::assertFalse($holds->isHeld('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z')));
        self::assertSame([str_repeat(self::GREEN, 40)], array_map(static fn (StartReviewAtHead $start): string => $start->head->hash, $this->commands->started), 'The release reviews nothing; only a rework that changes the head starts a review.');
    }

    public function testANewHeadOfAHeldPullRequestStartsItsOwnReviewWhileTheOldHeadStaysHeld(): void
    {
        $holds = $this->reviewedGreenHeadHeldForAnOutsideChange();
        $this->listing->opens('alpha', RecordedForge::change('7', self::NEXT_GREEN, '2026-11-02T10:05:00Z'));

        $this->tick();

        self::assertSame([str_repeat(self::GREEN, 40), str_repeat(self::NEXT_GREEN, 40)], array_map(static fn (StartReviewAtHead $start): string => $start->head->hash, $this->commands->started));
        self::assertTrue($holds->isHeld('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z')));
        self::assertFalse($holds->isHeld('alpha', RecordedForge::change('7', self::NEXT_GREEN, '2026-11-02T10:05:00Z')));
    }

    public function testATickThatQueuesNoPushedHeadLeavesTheReviewLaneQueueEmpty(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->tick();
        $this->entities->getConnection()->executeStatement('DELETE FROM review_lane_head');

        $this->tick();

        self::assertFalse($this->entities->getConnection()->fetchOne('SELECT 1 FROM review_lane_head'), 'An unchanged listing names no push.');
    }

    public function testATickRecordsTheListedPullRequestIntaktOpenedAsHandedToIntaktBeforeItsHeadDecision(): void
    {
        $doctrine = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $doctrine);
        $this->openings = new DoctrineLedger($doctrine, $this->clock);
        self::assertTrue($this->openings->append(new LedgerEvent(LedgerEventKind::ChangeOpened, '{"project":"alpha","branch":"feat\/1","head":"'.str_repeat(self::PENDING, 40).'","change":"1","opening":"created"}'))->succeeded());
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'), RecordedForge::change('2', self::PENDING, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame([LedgerEventKind::ChangeHandedToIntakt, LedgerEventKind::HandOverPublicationQueued, LedgerEventKind::ChangeNotHandedToIntakt, LedgerEventKind::HeadPending, LedgerEventKind::HeadPending], $this->ledger->kinds());
        self::assertSame(['1', '1', '2'], array_column(array_slice($this->ledger->payloads(), 0, 3), 'change'));
    }

    public function testAPullRequestListedBeforeItsOpeningRecordIsRecordedAsHandedToIntaktOnAnUnchangedListing(): void
    {
        $doctrine = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $doctrine);
        $openings = new DoctrineLedger($doctrine, $this->clock);
        $this->openings = $openings;
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->tick();
        self::assertTrue($openings->append(new LedgerEvent(LedgerEventKind::ChangeOpened, '{"project":"alpha","branch":"feat\/1","head":"'.str_repeat(self::PENDING, 40).'","change":"1","opening":"created"}'))->succeeded());

        $this->tick();

        self::assertSame(1, $this->listing->conditionalAnswers);
        self::assertSame([LedgerEventKind::ChangeNotHandedToIntakt, LedgerEventKind::HeadPending, LedgerEventKind::ChangeHandedToIntakt, LedgerEventKind::HandOverPublicationQueued], $this->ledger->kinds());
    }

    public function testOneUnreadableAuthorDoesNotKeepAnUnrelatedHeadFromBeingQueued(): void
    {
        $doctrine = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $doctrine);
        $this->openings = new DoctrineLedger($doctrine, $this->clock);
        self::assertTrue($this->openings->append(new LedgerEvent(LedgerEventKind::ChangeOpened, '{"project":"alpha","change":"1"}'))->succeeded());
        $authorship = self::createStub(ChangeAuthorship::class);
        $authorship->method('isCreatedByIntakt')->willThrowException(new ForgeReadFailed('Author unavailable'));
        $this->authorship = $authorship;
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'), RecordedForge::change('2', self::PENDING, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame([LedgerEventKind::HeadPending, LedgerEventKind::HeadPending], $this->ledger->kinds());
        self::assertSame(['1', '2'], array_column($this->ledger->payloads(), 'change'));
    }

    public function testATickThatOverlapsAnotherWhileItReadsAnAuthorRecordsNoSecondHandOver(): void
    {
        $doctrine = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $doctrine);
        $this->openings = new DoctrineLedger($doctrine, $this->clock);
        self::assertTrue($this->openings->append(new LedgerEvent(LedgerEventKind::ChangeOpened, '{"project":"alpha","change":"1"}'))->succeeded());
        $overlapped = false;
        $authorship = self::createStub(ChangeAuthorship::class);
        $authorship->method('isCreatedByIntakt')->willReturnCallback(function () use (&$overlapped): bool {
            if (!$overlapped) {
                $overlapped = true;
                $this->tick();
            }

            return true;
        });
        $this->authorship = $authorship;
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame([LedgerEventKind::ChangeHandedToIntakt, LedgerEventKind::HandOverPublicationQueued, LedgerEventKind::HeadPending], $this->ledger->kinds());
    }

    public function testAPendingHeadIsReadAgainOnceItsReadAgainTimeHasPassedEvenWhenTheListingIsUnchanged(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->tick();

        $this->clock->modify('+61 seconds');
        $this->tick();

        self::assertSame(1, $this->listing->fullReads);
        self::assertSame(1, $this->listing->conditionalAnswers);
        self::assertCount(2, $this->checks->asked);
    }

    public function testAPendingHeadIsReadAgainWhileTheForgeHoldsTheListingBack(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->tick();

        $this->clock->modify('+61 seconds');
        $this->listing->limitedUntil = $this->clock->now()->modify('+30 minutes');
        $this->tick();

        self::assertCount(2, $this->checks->asked);
    }

    public function testAForgePauseOverSeveralTicksCountsNoHeadFailureAndHandsTheHeadOverToNoOne(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->tick();
        $paused = $this->clock->now()->modify('+2 hours');
        $this->listing->limitedUntil = $paused;
        $this->checks->pausedUntil = $paused;

        foreach (range(1, 5) as $ignored) {
            $this->clock->modify('+20 minutes');
            $this->tick();
        }

        self::assertSame([LedgerEventKind::HeadPending], $this->ledger->kinds());
        self::assertSame(0, new PendingHeads($this->entities, $this->clock)->failuresOf('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z')));
    }

    public function testAForgePauseOverTwentyTicksAMinuteApartHandsTheHeadOverToNoOne(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->tick();
        $paused = $this->clock->now()->modify('+1 hour');
        $this->listing->limitedUntil = $paused;
        $this->checks->pausedUntil = $paused;

        foreach (range(1, 20) as $ignored) {
            $this->clock->modify('+1 minute');
            $this->tick();
        }

        self::assertNotContains(LedgerEventKind::HeadHandedOver, $this->ledger->kinds());
        self::assertNotContains(LedgerEventKind::HeadFailed, $this->ledger->kinds());
    }

    public function testAHeadWhoseCiReadAForgePauseRefusedIsReadAgainOnceThePauseHasEndedAndNotBefore(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->tick();
        $this->clock->modify('+61 seconds');
        // The listing goes on, because the pause starts between the listing and the CI reads of this tick.
        $this->checks->pausedUntil = $this->clock->now()->modify('+30 minutes');
        $this->tick();

        $this->clock->modify('+29 minutes');
        $this->tick();
        $readBeforeTheReset = count($this->checks->asked);
        $this->clock->modify('+61 seconds');
        $this->checks->pausedUntil = null;
        $this->tick();

        self::assertSame(1, $readBeforeTheReset);
        self::assertCount(2, $this->checks->asked);
        // Pending for more than 30 minutes by then, so the lane admits the head by age.
        self::assertSame([LedgerEventKind::HeadPending, LedgerEventKind::RoundQueued], $this->ledger->kinds());
    }

    public function testAForgePauseOnTwoHeadsOfOneTickStartsNoFailureBackOff(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'), RecordedForge::change('2', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->checks->pausedUntil = $this->clock->now()->modify('+30 minutes');

        $this->tick();

        self::assertSame([], new DoctrineHolds($this->entities, $this->clock)->sharedInEffect());
        self::assertSame([], $this->ledger->kinds());
    }

    public function testAHeadWhoseForgePauseCannotBeStoredIsBackedOffAloneWhileTheNextHeadOfTheTickStartsItsRound(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'), RecordedForge::change('2', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->checks->pausedUntil = $this->clock->now()->modify('+30 minutes');
        $this->checks->pausedHead = str_repeat(self::PENDING, 40);
        $this->handler = $this->handler(waits: new PendingHeads(new UnwritableQueries($this->entities), $this->clock));

        $this->tick();

        self::assertSame([LedgerEventKind::HeadFailed, LedgerEventKind::RoundQueued], $this->ledger->kinds());
        self::assertSame(['1', '2'], array_column($this->ledger->payloads(), 'change'));
        self::assertSame(1, new PendingHeads($this->entities, $this->clock)->failuresOf('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z')));
        $failed = array_find($this->logger->logged, static fn (array $line): bool => 'A head failed; it backs off alone.' === $line[0]);
        self::assertIsArray($failed);
        $exception = $failed[1]['exception'] ?? null;
        self::assertInstanceOf(RuntimeException::class, $exception);
        self::assertSame('the pending head cannot be written', $exception->getMessage());
    }

    public function testAHeadWhoseForgePauseAndBackOffCannotBeStoredStaysDueWhileTheNextHeadOfTheTickStartsItsRound(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'), RecordedForge::change('2', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->checks->pausedUntil = $this->clock->now()->modify('+30 minutes');
        $this->checks->pausedHead = str_repeat(self::PENDING, 40);
        $unwritable = new PendingHeads(new UnwritableQueries($this->entities), $this->clock);
        $this->handler = $this->handler(
            waits: $unwritable,
            backOffs: $unwritable,
        );

        $this->tick();

        self::assertSame([LedgerEventKind::RoundQueued], $this->ledger->kinds());
        self::assertSame(['2'], array_column($this->ledger->payloads(), 'change'));
        self::assertSame(0, new PendingHeads($this->entities, $this->clock)->failuresOf('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z')));
        self::assertContainsEquals(RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'), new PendingHeads($this->entities, $this->clock)->dueFor('alpha'));
        self::assertIsArray(array_find($this->logger->logged, static fn (array $line): bool => 'A head\'s back-off could not be stored; it stays due for the next tick.' === $line[0]));
    }

    public function testAPendingHeadIsNotReadAgainBeforeItsReadAgainTime(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->tick();

        $this->clock->modify('+59 seconds');
        $this->tick();

        self::assertCount(1, $this->checks->asked);
    }

    public function testAPendingHeadThatTurnedGreenStartsItsRoundAndIsNoLongerWaitedOn(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->tick();
        $this->listing->opens('alpha', RecordedForge::change('1', self::GREEN, '2026-11-02T10:00:30Z'));

        $this->tick();

        self::assertCount(1, $this->commands->started);
        self::assertSame(0, $this->entities->getRepository(PendingHead::class)->count([]));
    }

    public function testAGreenHeadKeepsTheMomentItsCiWasFirstReadGreenAfterItsRoundStarted(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('1', self::GREEN, '2026-11-02T10:00:00Z'));

        $this->tick();

        self::assertCount(1, $this->commands->started);
        self::assertSame('2026-11-02 10:00:00.000000', $this->greenSince('1'));
    }

    public function testAPendingHeadHasNoGreenMomentUntilItsCiTurnsGreen(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->tick();
        self::assertSame('', $this->greenSince('1'));

        $this->clock->modify('+5 minutes');
        $this->listing->opens('alpha', RecordedForge::change('1', self::GREEN, '2026-11-02T10:05:30Z'));
        $this->tick();

        self::assertSame('2026-11-02 10:05:00.000000', $this->greenSince('1'));
    }

    public function testAPendingHeadWhoseRowWentMissingIsReadAgainOnAnUnchangedListingAndStartsOneRoundOnceItsCiIsGreen(): void
    {
        $this->stuckPendingHead();
        $this->checks->recordAgain(str_repeat(self::PENDING, 40), 'pending-rerun-green');

        $this->tick();

        self::assertCount(1, $this->commands->started);
        self::assertSame([LedgerEventKind::HeadPending, LedgerEventKind::RoundQueued], $this->ledger->kinds());
        self::assertSame(1, $this->listing->fullReads);
        self::assertSame(1, $this->listing->conditionalAnswers);
        self::assertSame(0, $this->entities->getRepository(PendingHead::class)->count([]));
    }

    public function testAPendingHeadWhoseRowWentMissingIsReadAgainOnceItsCiIsRedAndStartsNoRound(): void
    {
        $this->stuckPendingHead();
        $this->checks->recordAgain(str_repeat(self::PENDING, 40), 'pending-rerun-red');

        $this->tick();

        self::assertSame([], $this->commands->started);
        self::assertSame([LedgerEventKind::HeadPending, LedgerEventKind::HeadRed], $this->ledger->kinds());
    }

    public function testTheRecheckOfAStuckPendingHeadNamesItsCauseInTheLog(): void
    {
        $this->stuckPendingHead();

        $this->tick();

        $logged = array_find($this->logger->logged, static fn (array $line): bool => 'A head waited for its CI without a pending row, so it is read again.' === $line[0]);
        self::assertIsArray($logged);
        self::assertSame('pending_row_missing', $logged[1]['cause']);
        self::assertSame('unchanged', $logged[1]['listing']);
        self::assertSame('1', $logged[1]['change']);
    }

    public function testAPendingHeadWhoseRowStillHoldsItsWaitIsNotRestoredNorReadBeforeItsTime(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->tick();
        $this->clock->modify('+30 seconds');

        $this->tick();

        self::assertCount(1, $this->checks->asked);
        self::assertSame([], array_filter($this->logger->logged, static fn (array $line): bool => str_starts_with($line[0], 'A head waited for its CI')));
    }

    public function testAHeadWhoseRoundStartedAfterItsPendingLineIsNotRestoredByTheOldLine(): void
    {
        $this->ledger = new InMemoryLedger(clock: $this->clock);
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->tick();
        $this->clock->modify('+61 seconds');
        $this->checks->recordAgain(str_repeat(self::PENDING, 40), 'pending-rerun-green');
        $this->tick();
        $this->clock->modify('+61 seconds');

        $this->tick();

        self::assertCount(2, $this->checks->asked);
        self::assertCount(1, $this->commands->started);
        self::assertSame([LedgerEventKind::HeadPending, LedgerEventKind::RoundQueued], $this->ledger->kinds());
    }

    public function testAHeadWithARoundIsNotRestoredAfterAPendingRerunEndedItsWaitWithoutALine(): void
    {
        $this->ledger = new InMemoryLedger(clock: $this->clock);
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->tick();
        $this->clock->modify('+61 seconds');
        $this->checks->recordAgain(str_repeat(self::PENDING, 40), 'pending-rerun-green');
        $this->tick();
        $this->clock->modify('+61 seconds');
        $this->checks->recordAgain(str_repeat(self::PENDING, 40), 'pending');
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:05:00Z'));
        $this->tick();
        $this->clock->modify('+61 seconds');
        $this->checks->recordAgain(str_repeat(self::PENDING, 40), 'pending-rerun-green');
        $this->tick();
        $this->clock->modify('+61 seconds');

        $this->tick();

        self::assertCount(4, $this->checks->asked);
        self::assertCount(1, $this->commands->started);
        self::assertSame(0, $this->entities->getRepository(PendingHead::class)->count([]));
        self::assertSame([LedgerEventKind::HeadPending, LedgerEventKind::RoundQueued, LedgerEventKind::HeadPending], $this->ledger->kinds());
    }

    public function testAHeadWhosePendingLineWaitsForItsCommitIsNotRestoredAsAWaitForCi(): void
    {
        $this->ledger = new InMemoryLedger(clock: $this->clock);
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->tick();
        $ledger = new WatcherLedger($this->ledger);
        $ledger->headAwaited('alpha', RecordedForge::change('1', self::GREEN, '2026-11-02T09:00:00Z'), $this->clock->now());
        $this->clock->modify('+61 seconds');

        self::assertFalse($ledger->waitsForItsCi('alpha', RecordedForge::change('1', self::GREEN, '2026-11-02T09:00:00Z'), $this->clock->now()));
    }

    // A drain stops new builds only, so the review lane goes on with the heads already pushed.
    public function testAGreenHeadQueuesItsRoundWhileADrainStopsNewBuilds(): void
    {
        new DoctrineHolds($this->entities, $this->clock)->hold(SharedHold::Drain, $this->clock->now()->modify('+1 hour'));
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertCount(1, $this->commands->started);
        self::assertSame([LedgerEventKind::RoundQueued], $this->ledger->kinds());
    }

    public function testAGreenHeadStartsExactlyOneRoundOnTheHeadWhoseCiWasRead(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();

        $start = new StartReview('alpha', "feat: add the thing\n\nThe body.\n\nReview it.", new RequestedRound('7', null, new ChangeSource('repo', 'main')));
        self::assertEquals([new StartReviewAtHead($start, new CommitId(str_repeat(self::GREEN, 40)))], $this->commands->started);
        self::assertSame([LedgerEventKind::RoundQueued], $this->ledger->kinds());
    }

    public function testAWatchedStartGivesThePullRequestTitleAndDescriptionFollowedByTheConfiguredInstructionAsItsTask(): void
    {
        $this->title = 'fix: stop the leak';
        $this->description = 'The cache now keeps a hundred entries.';

        $this->startRoundOnGreenHead();

        self::assertSame("fix: stop the leak\n\nThe cache now keeps a hundred entries.\n\nReview it.", $this->commands->started[0]->start->task);
    }

    public function testAWatchedStartOfAPullRequestWithoutADescriptionGivesTheTitleFollowedByTheConfiguredInstruction(): void
    {
        $this->title = 'fix: stop the leak';
        $this->description = '';

        $this->startRoundOnGreenHead();

        self::assertSame("fix: stop the leak\n\nReview it.", $this->commands->started[0]->start->task);
    }

    public function testTheStaleCheckAsksWithTheEditedDescriptionOnceAPersonChangedIt(): void
    {
        $this->startRoundOnGreenHead();
        $this->description = 'The body, with the migration named.';
        $this->listing->opens('alpha', RecordedForge::change('7', self::NEXT_GREEN, '2026-11-02T10:05:00Z'));

        $this->tick();

        self::assertSame("feat: add the thing\n\nThe body, with the migration named.\n\nReview it.", $this->queries->identitiesAsked[0]->round->start->task);
    }

    public function testTheStaleCheckAsksWithTheSameTaskTheRoundStartedWithWhileTheTitleAndInstructionStayTheSame(): void
    {
        $this->startRoundOnGreenHead();
        $this->listing->opens('alpha', RecordedForge::change('7', self::NEXT_GREEN, '2026-11-02T10:05:00Z'));

        $this->tick();

        self::assertSame($this->commands->started[0]->start->task, $this->queries->identitiesAsked[0]->round->start->task);
    }

    public function testTheStaleCheckAsksWithTheEditedTitleOnceAPersonChangedIt(): void
    {
        $this->startRoundOnGreenHead();
        $this->title = 'feat: add the thing and its docs';
        $this->listing->opens('alpha', RecordedForge::change('7', self::NEXT_GREEN, '2026-11-02T10:05:00Z'));

        $this->tick();

        self::assertSame("feat: add the thing and its docs\n\nThe body.\n\nReview it.", $this->queries->identitiesAsked[0]->round->start->task);
    }

    public function testTheStaleCheckAsksWithTheTaskTheNewRoundStartsWithWhenTheTitleIsEditedBetweenReads(): void
    {
        $this->startRoundOnGreenHead();
        $this->titleEditedOnEveryRead();
        $this->listing->opens('alpha', RecordedForge::change('7', self::NEXT_GREEN, '2026-11-02T10:05:00Z'));

        $this->tick();

        self::assertSame($this->commands->started[1]->start->task, $this->queries->identitiesAsked[0]->round->start->task);
    }

    public function testAMovedGreenHeadReadsItsTitleOnceForTheStaleCheckAndTheRoundStart(): void
    {
        $this->startRoundOnGreenHead();
        $readsBefore = $this->titleReads;
        $this->listing->opens('alpha', RecordedForge::change('7', self::NEXT_GREEN, '2026-11-02T10:05:00Z'));

        $this->tick();

        self::assertSame(1, $this->titleReads - $readsBefore);
    }

    public function testAGreenHeadWhoseTitleCannotBeReadStartsNoRound(): void
    {
        $this->titleCannotBeRead();
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame([], $this->commands->started);
    }

    public function testAGreenHeadWhoseTitleCannotBeReadBacksOffWithTheFailedRead(): void
    {
        $this->titleCannotBeRead();
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame([LedgerEventKind::HeadFailed], $this->ledger->kinds());
        self::assertSame(['change' => '7', 'cause' => ForgeReadFailed::class.': Title unavailable', 'failures' => 1], array_intersect_key($this->ledger->payloads()[0], array_flip(['change', 'cause', 'failures'])));
    }

    public function testAMovedHeadWhoseTitleCannotBeReadBacksOffWithoutAskingTheVerdictIdentity(): void
    {
        $this->startRoundOnGreenHead();
        $this->titleCannotBeRead();
        $this->listing->opens('alpha', RecordedForge::change('7', self::NEXT_GREEN, '2026-11-02T10:05:00Z'));

        $this->tick();

        self::assertSame([], $this->queries->identitiesAsked);
        self::assertSame(LedgerEventKind::HeadFailed, array_last($this->ledger->kinds()));
    }

    public function testTheSteeringLabelsOfThePullRequestReachTheRoundItStarts(): void
    {
        $this->steering = new Labels('review:full', 'model:strong');

        $this->startRoundOnGreenHead();

        self::assertSame(['review:full', 'model:strong'], [...$this->commands->started[0]->start->labels]);
    }

    public function testTheStaleCheckJudgesAnEarlierRoundByTheLabelsItStartedWithNotByTheLabelsReadAgain(): void
    {
        $this->steering = new Labels('review:full');
        $this->startRoundOnGreenHead();
        $this->steering = new Labels();
        $this->listing->opens('alpha', RecordedForge::change('7', self::NEXT_GREEN, '2026-11-02T10:05:00Z'));

        $this->tick();

        self::assertSame(['review:full'], [...$this->queries->identitiesAsked[0]->round->start->labels]);
    }

    // Evidence E1 of #3944 over the recorded listing, because a build has no forge access and the owner checks the live pull request after merge.
    public function testThePullRequestWhoseRoundATickQueuesCarriesTheInReviewLabelAfterThatTick(): void
    {
        $before = $this->statusLabels->on('7');

        $this->startRoundOnGreenHead();

        self::assertSame([[], ['status:in-review']], [$before, $this->statusLabels->on('7')]);
    }

    public function testAnOpenPullRequestWithoutARoundGetsNoStatusLabel(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame([[], 0], [$this->statusLabels->on('1'), $this->statusLabels->writes]);
    }

    public function testAnUnchangedPullRequestWhoseReconcileFailedIsReconciledAgainOnTheNextPass(): void
    {
        $this->statusLabels->readsToFail = 1;
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->tickFailingWith('The labels of 7 could not be read.');
        $failed = $this->statusLabels->on('7');

        $this->tick();

        self::assertSame([[], ['status:in-review'], 1], [$failed, $this->statusLabels->on('7'), $this->listing->conditionalAnswers]);
    }

    public function testAPullRequestWhoseHeadIsNotDueTakesTheStatusOfItsStoredRoundOnTheNextPass(): void
    {
        $this->startRoundOnGreenHead();
        $this->roundStatus = ReviewStatus::WaitingOnYou;

        $this->tick();

        self::assertSame([['status:waiting-on-you'], 2, 1], [$this->statusLabels->on('7'), $this->statusLabels->writes, $this->listing->conditionalAnswers]);
    }

    // Over Review's own store, because only it knows whether the publication of a judged round ran.
    public function testAJudgedRoundWhosePublicationHasNotRunStaysInReviewUntilTheNextPassAfterItsPublication(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $this->latest = $fixture->latestStatus();
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change(RoundFixture::CHANGE, self::GREEN, '2026-11-02T09:00:00Z'));
        $roundId = $this->judgedRound($fixture);
        $this->tick();
        $judged = $this->statusLabels->on(RoundFixture::CHANGE);
        $rounds = $fixture->transactions();
        // Pending, the owner ask on an approved protected head, because only a publication that waits on the owner moves the label.
        $rounds->recordPublication($rounds->stored($roundId), HeadStatus::Pending, OwnerFindings::None);
        $this->ownerAskedAt($fixture, RoundFixture::CHANGE, $roundId);

        $this->tick();

        self::assertSame([['status:in-review'], ['status:waiting-on-you'], 2], [$judged, $this->statusLabels->on(RoundFixture::CHANGE), $this->statusLabels->writes]);
    }

    public function testWhenTheRoundLookupOfTheFirstOfTwoOpenPullRequestsFailsTheSecondStillGetsItsLabelAndTheFirstFailureSurfaces(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'), RecordedForge::change('8', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->unreadableRounds = ['7'];

        try {
            $this->tick();
            self::fail('The failed round lookup was swallowed.');
        } catch (RuntimeException $failure) {
            self::assertSame('The rounds of 7 cannot be read.', $failure->getMessage());
        }

        $logged = array_find($this->logger->logged, static fn (array $line): bool => 'The status label of {change} of {project} was not reconciled: {reason}' === $line[0]);
        self::assertSame([['status:in-review'], '7', 'alpha'], [$this->statusLabels->on('8'), $logged[1]['change'] ?? null, $logged[1]['project'] ?? null]);
    }

    public function testWhenTheLabelsReadOfTheFirstOfTwoOpenPullRequestsFailsTheSecondStillGetsItsLabelAndTheTickReportsTheFailure(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'), RecordedForge::change('8', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->statusLabels->readsToFail = 1;

        $this->tickFailingWith('The labels of 7 could not be read.');

        self::assertSame([[], ['status:in-review']], [$this->statusLabels->on('7'), $this->statusLabels->on('8')]);
    }

    public function testATickRecordsTheOwnersApprovalOfAnOpenHead(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->ownerApprovals->approved = ['7'];

        $this->tick();

        self::assertSame([['7'], ['status:in-review']], [$this->approvedChanges(), $this->statusLabels->on('7')]);
    }

    public function testWhenTheApprovalReadOfTheFirstOfTwoOpenPullRequestsFailsTheSecondIsStillApprovedAndBothAreLabeled(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'), RecordedForge::change('8', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->ownerApprovals->unreadable = ['7'];
        $this->ownerApprovals->approved = ['8'];

        $this->tickFailingWith('The comments of 7 could not be read.');

        $logged = array_find($this->logger->logged, static fn (array $line): bool => 'The owner decision on {change} of {project} was not read: {reason}' === $line[0]);
        self::assertSame([['8'], ['status:in-review'], ['status:in-review'], '7', 'alpha'], [$this->approvedChanges(), $this->statusLabels->on('7'), $this->statusLabels->on('8'), $logged[1]['change'] ?? null, $logged[1]['project'] ?? null]);
    }

    public function testATickMarksAnOpenHeadReadOnlyWhenItsOwnersDecisionCouldBeRead(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'), RecordedForge::change('8', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->ownerApprovals->unreadable = ['7'];

        $this->tickFailingWith('The comments of 7 could not be read.');

        self::assertSame([false, true], [$this->lastReadOf('7')->coversTheOwnersDecision(), $this->lastReadOf('8')->coversTheOwnersDecision()]);
    }

    // Otherwise a hand-over to landing would wait for a listing that shows a change, although nothing changes any more.
    public function testAnUnchangedListingRenewsTheTimeOfTheLastRead(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->tick();
        $this->clock->modify('+1 minute');
        $before = $this->lastReadOf('7')->beganAtOrAfter($this->clock->now());

        $this->tick();

        self::assertSame([1, false, true], [$this->listing->conditionalAnswers, $before, $this->lastReadOf('7')->beganAtOrAfter($this->clock->now())]);
    }

    public function testEveryOpenPullRequestIsAskedForItsReviewCycleHandOverWhetherOrNotItHasARound(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'), RecordedForge::change('8', self::GREEN, '2026-11-02T09:00:00Z'));
        $recovery = $this->recovery;

        $this->tick();
        $this->tick();

        self::assertSame(['alpha#7', 'alpha#8', 'alpha#7', 'alpha#8'], $recovery->asked);
    }

    public function testEveryOpenPullRequestOnEveryPassIsAskedForItsUnpublishedVerdictAlsoWhenItsListingDidNotChange(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'), RecordedForge::change('8', self::GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();
        $this->tick();

        self::assertSame(['alpha#7', 'alpha#8', 'alpha#7', 'alpha#8'], $this->publication->asked);
    }

    public function testWhenTheVerdictRetryOfTheFirstOfTwoPullRequestsFailsTheSecondIsStillAskedAndTheTickReportsTheFailure(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'), RecordedForge::change('8', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->publication->failing = ['7'];

        $this->tickFailingWith('The verdict of 7 could not be queued.');

        $logged = array_find($this->logger->logged, static fn (array $line): bool => 'The verdict publication of {change} of {project} was not retried: {reason}' === $line[0]);
        self::assertSame([['alpha#7', 'alpha#8'], '7'], [$this->publication->asked, $logged[1]['change'] ?? null]);
    }

    public function testEveryOpenPullRequestOnEveryPassIsAskedForItsStrandedRoundAlsoWhenItsListingDidNotChange(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'), RecordedForge::change('8', self::GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();
        $this->tick();

        self::assertSame(['alpha#7', 'alpha#8', 'alpha#7', 'alpha#8'], $this->roundRecovery->asked);
    }

    public function testWhenTheRoundRecoveryOfTheFirstPullRequestFailsThePublicationRetryAndTheSecondAreStillAskedAndTheTickReportsTheFailure(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'), RecordedForge::change('8', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->roundRecovery->failing = ['7'];

        $this->tickFailingWith('The round of 7 could not be recovered.');

        $logged = array_find($this->logger->logged, static fn (array $line): bool => 'The review round of {change} of {project} was not recovered: {reason}' === $line[0]);
        self::assertSame([['alpha#7', 'alpha#8'], ['alpha#7', 'alpha#8'], '7'], [$this->roundRecovery->asked, $this->publication->asked, $logged[1]['change'] ?? null]);
    }

    public function testWhenTheHandOverReadOfTheFirstOfTwoPullRequestsFailsTheSecondIsStillAskedAndTheTickReportsTheFailure(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'), RecordedForge::change('8', self::GREEN, '2026-11-02T09:00:00Z'));
        $recovery = $this->recovery;
        $recovery->failing = ['7'];

        $this->tickFailingWith('The hand-over of 7 could not be read.');

        $logged = array_find($this->logger->logged, static fn (array $line): bool => 'The review cycle hand-over of {change} of {project} was not looked at: {reason}' === $line[0]);
        self::assertSame([['alpha#7', 'alpha#8'], '7'], [$recovery->asked, $logged[1]['change'] ?? null]);
    }

    public function testEveryOpenPullRequestOnEveryPassIsAskedForItsSizeHandOverAlsoWhenItsListingDidNotChange(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'), RecordedForge::change('8', self::GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();
        $this->tick();

        self::assertSame(['alpha#7', 'alpha#8', 'alpha#7', 'alpha#8'], $this->sizeRecovery->asked);
    }

    public function testWhenTheSizeHandOverReadOfTheFirstPullRequestFailsItsOtherRetriesAndTheSecondAreStillAskedAndTheTickReportsTheFailure(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'), RecordedForge::change('8', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->sizeRecovery->failing = ['7'];

        $this->tickFailingWith('The size hand-over of 7 could not be read.');

        $logged = array_find($this->logger->logged, static fn (array $line): bool => 'The size hand-over of {change} of {project} was not looked at: {reason}' === $line[0]);
        self::assertSame([['alpha#7', 'alpha#8'], ['alpha#7', 'alpha#8'], '7'], [$this->sizeRecovery->asked, $this->publication->asked, $logged[1]['change'] ?? null]);
    }

    public function testAFailedReadOfACycleHandOverLeavesTheSizeHandOverOfTheSamePullRequestAsked(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->recovery->failing = ['7'];

        $this->tickFailingWith('The hand-over of 7 could not be read.');

        self::assertSame(['alpha#7'], $this->sizeRecovery->asked);
    }

    public function testEveryOpenPullRequestOnEveryPassIsAskedForItsFailedBootAlsoWhenItsListingDidNotChange(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'), RecordedForge::change('8', self::GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();
        $this->tick();

        self::assertSame(['alpha#7', 'alpha#8', 'alpha#7', 'alpha#8'], $this->bootRecovery->asked);
    }

    public function testWhenTheFailedBootReadOfTheFirstPullRequestFailsItsOtherRetriesAndTheSecondAreStillAskedAndTheTickReportsTheFailure(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'), RecordedForge::change('8', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->bootRecovery->failing = ['7'];

        $this->tickFailingWith('The failed boot hand-over of 7 could not be read.');

        $logged = array_find($this->logger->logged, static fn (array $line): bool => 'The failed boot hand-over of {change} of {project} was not looked at: {reason}' === $line[0]);
        self::assertSame([['alpha#7', 'alpha#8'], ['alpha#7', 'alpha#8'], '7'], [$this->bootRecovery->asked, $this->publication->asked, $logged[1]['change'] ?? null]);
    }

    public function testAFailedReadOfASizeHandOverLeavesTheFailedBootOfTheSamePullRequestAsked(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->sizeRecovery->failing = ['7'];

        $this->tickFailingWith('The size hand-over of 7 could not be read.');

        self::assertSame(['alpha#7'], $this->bootRecovery->asked);
    }

    public function testWhenTheLabelsReadOfAPullRequestFailsItsApprovalIsStillRecordedAndTheTickReportsTheLabelFailure(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'), RecordedForge::change('8', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->statusLabels->readsToFail = 1;
        $this->ownerApprovals->unreadable = ['8'];
        $this->ownerApprovals->approved = ['7'];

        $this->tickFailingWith('The labels of 7 could not be read.');

        $logged = array_find($this->logger->logged, static fn (array $line): bool => 'The owner decision on {change} of {project} was not read: {reason}' === $line[0]);
        self::assertSame([['7'], ['status:in-review'], '8'], [$this->approvedChanges(), $this->statusLabels->on('8'), $logged[1]['change'] ?? null]);
    }

    public function testWhenTheApprovalAndTheLabelsReadOfOnePullRequestBothFailTheTickReportsTheApprovalFailureThatCameFirst(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->ownerApprovals->unreadable = ['7'];
        $this->statusLabels->readsToFail = 1;

        $this->tickFailingWith('The comments of 7 could not be read.');

        self::assertSame([], $this->statusLabels->on('7'));
    }

    public function testATickWhoseHeadStepAndStatusPassBothFailReportsTheHeadFailure(): void
    {
        $this->startRoundOnGreenHead();
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'), RecordedForge::change('6', self::UNREADABLE, '2026-11-02T09:00:00Z'));
        $this->unreadableRounds = ['7'];
        $this->useLedger(new InMemoryLedger(0));

        $this->tickExpectingFailure();

        $logged = array_find($this->logger->logged, static fn (array $line): bool => 'The status pass of {project} failed after its head step failed: {reason}' === $line[0]);
        self::assertSame(['alpha', 'The rounds of 7 cannot be read.'], [$logged[1]['project'] ?? null, $logged[1]['reason'] ?? null]);
    }

    public function testAGreenHeadSeenAgainOnASecondTickStartsNoSecondRound(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->tick();
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:30:00Z'));

        $this->tick();

        self::assertCount(1, $this->commands->started);
        self::assertSame(0, $this->entities->getRepository(PendingHead::class)->count([]));
    }

    public function testTwoTicksOnTheSameGreenHeadStartOneRoundWhenTheSecondRunsInsideTheFirstStart(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->commands->whileStarting = function (): void {
            $this->commands->whileStarting = null;
            $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:30:00Z'));
            $this->tick();
        };

        $this->tick();
        $this->tick();

        self::assertCount(1, $this->commands->started);
        self::assertSame([LedgerEventKind::RoundQueued], $this->ledger->kinds());
    }

    public function testAHeadThatAnotherTickSettledBeforeThisTickTookItsLockIsNotSettledAgain(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->locks->beforeChangeLock = function (): void {
            $this->listing->opens('alpha', RecordedForge::change('7', self::PENDING, '2026-11-02T09:30:00Z'));
            $this->tick();
        };

        $this->tick();

        self::assertSame([], $this->commands->started);
        self::assertSame([LedgerEventKind::HeadPending], $this->ledger->kinds());
    }

    public function testANewerHeadQueuedBeforeThisTickTookItsLockIsTheHeadThisTickSettles(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::PENDING, '2026-11-02T09:00:00Z'));
        // Queued in the review lane too, because the other tick's listing queues each head it records there.
        $this->locks->beforeChangeLock = function (): void {
            new PendingHeads($this->entities, $this->clock)->enqueue('alpha', [RecordedForge::change('7', self::GREEN, '2026-11-02T09:30:00Z')]);
            $this->pushedHeads()->queue('alpha', new ChangeId('7'), new CommitId(str_repeat(self::GREEN, 40)));
        };

        $this->tick();

        self::assertCount(1, $this->commands->started);
        self::assertEquals(new CommitId(str_repeat(self::GREEN, 40)), $this->commands->started[0]->head);
    }

    public function testALockStoreThatFailsWhileAHeadLockIsTakenStartsTheFailureBackOff(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->locks->beforeChangeLock = static fn () => throw new LockStorageException('the lock store is down');

        try {
            $this->tick();
            self::fail('A lock store that fails must fail the tick.');
        } catch (LockAcquiringException) {
            // Expected: the tick fails, so the head stays due for the next one.
        }

        self::assertSame([SharedHold::FailureBackOff], new DoctrineHolds($this->entities, $this->clock)->sharedInEffect());
        self::assertSame([], $this->commands->started);
    }

    public function testALockStoreThatFailsWhileAHeadLockIsGivenBackStartsTheFailureBackOff(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->locks->deleteFailure = new LockStorageException('the lock store is down');

        try {
            $this->tick();
            self::fail('A lock store that fails must fail the tick.');
        } catch (LockReleasingException) {
            // Expected, because the tick must fail; the lock lapses with its time to live.
        }

        self::assertSame([SharedHold::FailureBackOff], new DoctrineHolds($this->entities, $this->clock)->sharedInEffect());
    }

    public function testAHeadLockHeldByAnotherTickStartsNoFailureBackOff(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        // Not released on destruction, because the other tick still holds it when this tick tries.
        $this->locks->beforeChangeLock = fn (Key $key): bool => new LockFactory($this->locks)->createLock((string) $key, autoRelease: false)->acquire();

        $this->tick();

        self::assertSame([], new DoctrineHolds($this->entities, $this->clock)->sharedInEffect());
        self::assertSame([], $this->commands->started);
    }

    public function testEveryHeadLockIsGivenBackBeforeTheFailureOfTheFirstIsReportedOnce(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('6', self::PENDING, '2026-11-02T09:00:00Z'), RecordedForge::change('7', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->locks->deleteFailure = new LockStorageException('the lock store is down');
        $givenBackWhenReported = [];
        $installWide = self::createStub(InstallWideFailures::class);
        $installWide->method('lockStoreFailed')->willReturnCallback(function () use (&$givenBackWhenReported): void {
            $givenBackWhenReported[] = $this->locks->changeLocksGivenBack;
        });
        $this->handler = $this->handler($installWide);

        try {
            $this->tick();
            self::fail('A lock store that fails must fail the tick.');
        } catch (LockReleasingException $failure) {
            self::assertSame('the lock store is down', $failure->getPrevious()?->getMessage());
        }

        self::assertCount(1, $givenBackWhenReported);
        self::assertCount(1, $givenBackWhenReported[0]);
    }

    public function testAFailureOfTheTickIsRethrownWhenGivingBackItsHeadLockFailsToo(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('6', self::UNREADABLE, '2026-11-02T09:00:00Z'));
        $this->useLedger(new InMemoryLedger(0));
        $this->locks->deleteFailure = new LockStorageException('the lock store is down');

        $this->tickExpectingFailure();

        self::assertSame([SharedHold::FailureBackOff], new DoctrineHolds($this->entities, $this->clock)->sharedInEffect());
        $reported = array_first(array_filter($this->logger->logged, static fn (array $line): bool => 'the lock store failed' === ($line[1]['cause'] ?? null)));
        self::assertIsArray($reported);
        $exception = $reported[1]['exception'] ?? null;
        self::assertInstanceOf(LockReleasingException::class, $exception);
        self::assertSame('the lock store is down', $exception->getPrevious()?->getMessage());
    }

    public function testAFailureOfTheTickIsRethrownWhenTheLockStoreStaysDownWhileItsHeadLockIsGivenBack(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('6', self::UNREADABLE, '2026-11-02T09:00:00Z'));
        $this->useLedger(new InMemoryLedger(0));
        $this->locks->changeLocksStayDown = true;

        $this->tickExpectingFailure();

        self::assertSame([SharedHold::FailureBackOff], new DoctrineHolds($this->entities, $this->clock)->sharedInEffect());
    }

    public function testTheFirstFailedGiveBackIsRethrownWhenTheLockStoreStaysDown(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->locks->changeLocksStayDown = true;

        try {
            $this->tick();
            self::fail('A lock store that fails must fail the tick.');
        } catch (LockReleasingException $failure) {
            self::assertSame('the lock store is down', $failure->getPrevious()?->getMessage());
        }
    }

    public function testAFailureOfTheTickIsRethrownWhenReportingTheLockStoreFailureFailsToo(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('6', self::UNREADABLE, '2026-11-02T09:00:00Z'));
        $this->useLedger(new InMemoryLedger(0));
        $this->locks->deleteFailure = new LockStorageException('the lock store is down');
        $this->handler = $this->handler($this->installWideThatCannotRecordAHold());

        $this->tickExpectingFailure();

        self::assertTrue($this->loggedTheUnwrittenHold());
    }

    public function testAFailedGiveBackIsRethrownWhenReportingItFailsToo(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->locks->deleteFailure = new LockStorageException('the lock store is down');
        $this->handler = $this->handler($this->installWideThatCannotRecordAHold());

        try {
            $this->tick();
            self::fail('A lock store that fails must fail the tick.');
        } catch (LockReleasingException $failure) {
            self::assertSame('the lock store is down', $failure->getPrevious()?->getMessage());
        }

        self::assertTrue($this->loggedTheUnwrittenHold());
    }

    public function testAFailedStartIsTriedAgainOnceItsBackOffHasPassedEvenWhenTheListingIsUnchanged(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->commands->whileStarting = $this->failAlways();
        $this->tick();
        $this->commands->whileStarting = null;

        $this->clock->modify('+61 seconds');
        $this->tick();

        self::assertSame(1, $this->listing->conditionalAnswers);
        self::assertCount(2, $this->commands->started);
        self::assertSame([LedgerEventKind::HeadFailed, LedgerEventKind::RoundQueued], $this->ledger->kinds());
    }

    public function testAFailedStartIsNotTriedAgainBeforeItsBackOffHasPassed(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->commands->whileStarting = $this->failAlways();
        $this->tick();
        $this->commands->whileStarting = null;

        $this->clock->modify('+59 seconds');
        $this->tick();

        self::assertCount(1, $this->commands->started);
    }

    public function testAGreenHeadWhileOfflineQueuesNoRoundAndCountsNoHeadFailure(): void
    {
        $green = RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z');
        $this->listing->opens('alpha', $green);
        $this->network->offline = true;

        $this->tick();

        self::assertSame([], $this->commands->started);
        self::assertSame(0, new PendingHeads($this->entities, $this->clock)->failuresOf('alpha', $green));
        self::assertNotContains(LedgerEventKind::HeadFailed, $this->ledger->kinds());
    }

    public function testAGreenHeadRefusedOfflineStartsItsRoundOnTheNextTickOnceOnlineWithoutAClockAdvance(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->network->offline = true;
        $this->tick();

        $this->network->offline = false;
        $this->tick();

        self::assertCount(1, $this->commands->started);
        self::assertSame([LedgerEventKind::RoundQueued], $this->ledger->kinds());
    }

    public function testAStartTheReviewRefusesAfterTheTickAskedTheGateCountsNoHeadFailureAndLeavesTheHeadDue(): void
    {
        $green = RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z');
        $this->listing->opens('alpha', $green);
        $container = self::getContainer();
        $connectivity = $container->get(Connectivity::class);
        self::assertInstanceOf(ScriptedConnectivity::class, $connectivity);
        $this->commands->whileStarting = static function () use ($container, $connectivity): void {
            $connectivity->answer = Reachability::Offline;
            $container->get('command.bus')->dispatch(new RoundFixture($container)->commandFor('7', 1));
        };
        $this->tick();
        $connectivity->answer = Reachability::Online;
        $this->commands->whileStarting = null;

        $this->tick();

        self::assertCount(2, $this->commands->started);
        self::assertSame(0, new PendingHeads($this->entities, $this->clock)->failuresOf('alpha', $green));
        self::assertSame([LedgerEventKind::RoundQueued], $this->ledger->kinds());
    }

    public function testAHeadStepThatFailsWhileTheNetworkIsOfflineRecordsNoHeadFailureAndNoInstallWideFailure(): void
    {
        $green = RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z');
        $this->listing->opens('alpha', $green);
        $installWide = $this->createMock(InstallWideFailures::class);
        $installWide->expects(self::never())->method(self::anything());
        $this->handler = $this->handler($installWide);
        $connectivity = $this->connectivity;
        $this->commands->whileStarting = static function () use ($connectivity): void {
            $connectivity->answer = Reachability::Offline;

            throw new RuntimeException('the review start failed while the network was down');
        };

        $this->tick();

        self::assertSame(0, new PendingHeads($this->entities, $this->clock)->failuresOf('alpha', $green));
        self::assertSame([], $this->ledger->kinds());
        self::assertSame(0, $this->entities->getRepository(ItemFailureRecord::class)->count([]));
    }

    public function testAHeadWhoseStepFailedWhileOfflineStartsItsRoundOnTheNextTickOnceOnlineWithoutAClockAdvance(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        $connectivity = $this->connectivity;
        $this->commands->whileStarting = static function () use ($connectivity): void {
            $connectivity->answer = Reachability::Offline;

            throw new RuntimeException('the review start failed while the network was down');
        };
        $this->tick();
        $connectivity->answer = Reachability::Online;
        $this->commands->whileStarting = null;

        $this->tick();

        self::assertCount(2, $this->commands->started);
        self::assertSame([LedgerEventKind::RoundQueued], $this->ledger->kinds());
    }

    public function testATickWhileTheNetworkIsOfflineStartsNoLookAtHeads(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->connectivity->answer = Reachability::Offline;

        $this->tick();

        self::assertSame([], $this->listing->received);
        self::assertSame(0, $this->entities->getRepository(PendingHead::class)->count([]));
        self::assertSame([], $this->commands->started);
        self::assertSame([], $this->ledger->kinds());
    }

    public function testAHeadStepThatFailsWhileOnlineCountsOneHeadFailureAndOneInstallWideFailureAsBefore(): void
    {
        $green = RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z');
        $this->listing->opens('alpha', $green);
        $this->commands->whileStarting = $this->failAlways();

        $this->tick();

        self::assertSame(1, new PendingHeads($this->entities, $this->clock)->failuresOf('alpha', $green));
        self::assertSame([LedgerEventKind::HeadFailed], $this->ledger->kinds());
        self::assertSame(1, $this->entities->getRepository(ItemFailureRecord::class)->count([]));
    }

    public function testAHeadTheCloneCannotFetchWaitsForItsHeadAndCountsNoFailure(): void
    {
        $green = RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z');
        $this->listing->opens('alpha', $green);
        $this->commands->whileStarting = $this->headNotFetched();

        $this->tick();

        self::assertSame(0, new PendingHeads($this->entities, $this->clock)->failuresOf('alpha', $green));
        self::assertSame([LedgerEventKind::HeadPending], $this->ledger->kinds());
        self::assertSame(HeadPendingCause::HeadNotFetched->value, $this->ledger->payloads()[0]['cause']);
        self::assertSame(0, $this->entities->getRepository(ItemFailureRecord::class)->count([]));
    }

    public function testAHeadWaitingForItsHeadIsNeverHandedOverHoweverOftenTheFetchFails(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->commands->whileStarting = $this->headNotFetched();

        $this->tickEvery('+61 seconds', 6);

        self::assertCount(6, $this->commands->started);
        self::assertSame(array_fill(0, 6, LedgerEventKind::HeadPending), $this->ledger->kinds());
    }

    public function testAHeadWaitingForItsHeadStartsItsRoundOnceItIsFetched(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->commands->whileStarting = $this->headNotFetched();
        $this->tick();
        $this->commands->whileStarting = null;

        $this->clock->modify('+61 seconds');
        $this->tick();

        self::assertSame([LedgerEventKind::HeadPending, LedgerEventKind::RoundQueued], $this->ledger->kinds());
    }

    public function testATickWhoseHeadsAllSucceedAsksTheNetworkOnlyOnceAtItsStart(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'), RecordedForge::change('8', self::NEXT_GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertCount(2, $this->commands->started);
        self::assertSame(1, $this->connectivity->asked);
    }

    public function testAStartThatFailsInsideTheReviewForAnotherReasonIsStillAHeadFailure(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->commands->whileStarting = static fn () => throw new RuntimeException('the review start failed');

        $this->tick();

        self::assertSame([LedgerEventKind::HeadFailed], $this->ledger->kinds());
    }

    public function testAFailedStartLeavesNoRoundRecordedForItsHead(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->commands->whileStarting = $this->failAlways();

        $this->tick();

        self::assertSame(0, $this->entities->getRepository(StartedRound::class)->count([]));
        self::assertSame(1, $this->entities->getRepository(PendingHead::class)->count([]));
    }

    public function testAHeadThatCannotStartIsBackedOffAloneWhileTheNextHeadStartsItsRoundInTheSameTick(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'), RecordedForge::change('8', self::NEXT_GREEN, '2026-11-02T09:00:00Z'));
        $this->commands->whileStarting = static function (StartReviewAtHead $command): void {
            if ('7' === $command->start->round->change) {
                throw new RuntimeException('the start of 7 fails');
            }
        };

        $this->tick();

        self::assertSame([LedgerEventKind::HeadFailed, LedgerEventKind::RoundQueued], $this->ledger->kinds());
        self::assertSame(['7', '8'], array_column($this->ledger->payloads(), 'change'));
    }

    public function testAHeadWhoseFailedFlushClosesTheEntityManagerIsBackedOffAloneWhileTheNextHeadStartsItsRoundInTheSameTick(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'), RecordedForge::change('8', self::NEXT_GREEN, '2026-11-02T09:00:00Z'));
        $connection = $this->entities->getConnection();
        $this->commands->whileStarting = static function (StartReviewAtHead $command) use ($connection): void {
            if ('7' === $command->start->round->change) {
                // A row the start does not expect, so the flush of its own row breaks the key and closes the entity manager; typed booleans, because PostgreSQL refuses an integer in a boolean column.
                $connection->insert('watcher_started_round', [
                    'project' => 'alpha',
                    'change_ref' => '7',
                    'head' => $command->head->hash,
                    'round_id' => 'other',
                    'stale' => false,
                    'queued_recorded' => false,
                    'labels' => [],
                ], ['stale' => Types::BOOLEAN, 'queued_recorded' => Types::BOOLEAN, 'labels' => Types::JSON]);
            }
        };

        $this->tick();

        self::assertSame([LedgerEventKind::HeadFailed, LedgerEventKind::RoundQueued], $this->ledger->kinds());
        self::assertSame(['7', '8'], array_column($this->ledger->payloads(), 'change'));
        $cause = $this->ledger->payloads()[0]['cause'];
        self::assertIsString($cause);
        self::assertStringStartsWith(UniqueConstraintViolationException::class.':', $cause);
    }

    public function testAHeadWhoseFailureMessageIsNotUtf8IsBackedOffAloneWhileTheNextHeadStartsItsRoundInTheSameTick(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'), RecordedForge::change('8', self::NEXT_GREEN, '2026-11-02T09:00:00Z'));
        $this->commands->whileStarting = static function (StartReviewAtHead $command): void {
            if ('7' === $command->start->round->change) {
                throw new RuntimeException("no such path: \xFF");
            }
        };

        $this->tick();

        self::assertSame([LedgerEventKind::HeadFailed, LedgerEventKind::RoundQueued], $this->ledger->kinds());
        self::assertSame('RuntimeException: no such path: ?', $this->ledger->payloads()[0]['cause']);
    }

    public function testAHeadWhoseCiCannotBeReadIsBackedOffAloneWhileTheNextHeadStartsItsRoundInTheSameTick(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('6', self::UNREADABLE, '2026-11-02T09:00:00Z'), RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame([LedgerEventKind::HeadFailed, LedgerEventKind::RoundQueued], $this->ledger->kinds());
        self::assertSame(['change' => '6', 'cause' => 'LogicException: Not a recording: ', 'failures' => 1, 'retry_at' => '2026-11-02T10:01:00+00:00'], array_intersect_key($this->ledger->payloads()[0], array_flip(['change', 'cause', 'failures', 'retry_at'])));
        self::assertSame('7', $this->ledger->payloads()[1]['change']);
    }

    public function testAHeadWhoseInstallWideRecordFailsStillBacksOffAloneAndTheNextHeadStartsItsRound(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('6', self::UNREADABLE, '2026-11-02T09:00:00Z'), RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        $installWide = self::createStub(InstallWideFailures::class);
        $installWide->method('itemFailed')->willThrowException(new RuntimeException('budget_item_failure is locked'));
        $this->handler = $this->handler($installWide);

        $this->tick();

        self::assertSame(1, new PendingHeads($this->entities, $this->clock)->failuresOf('alpha', RecordedForge::change('6', self::UNREADABLE, '2026-11-02T09:00:00Z')));
        self::assertSame([LedgerEventKind::HeadFailed, LedgerEventKind::RoundQueued], $this->ledger->kinds());
        self::assertSame('7', $this->ledger->payloads()[1]['change']);
        $notRecorded = array_find($this->logger->logged, static fn (array $line): bool => 'The install-wide failure record failed; the head still backs off alone.' === $line[0]);
        self::assertIsArray($notRecorded);
        $exception = $notRecorded[1]['exception'] ?? null;
        self::assertInstanceOf(RuntimeException::class, $exception);
        self::assertSame('budget_item_failure is locked', $exception->getMessage());
    }

    public function testTheSameErrorOnTwoHeadsOfOneTickStartsTheFailureBackOff(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('6', self::UNREADABLE, '2026-11-02T09:00:00Z'), RecordedForge::change('8', self::UNREADABLE, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame([SharedHold::FailureBackOff], new DoctrineHolds($this->entities, $this->clock)->sharedInEffect());
        self::assertSame([LedgerEventKind::HeadFailed, LedgerEventKind::HeadFailed], $this->ledger->kinds());
    }

    public function testAHeadThatFailsIsLoggedAsAnErrorWithItsException(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('6', self::UNREADABLE, '2026-11-02T09:00:00Z'));

        $this->tick();

        $errors = array_values(array_filter($this->logger->logged, static fn (array $line): bool => isset($line[1]['exception'])));
        self::assertCount(1, $errors);
        self::assertSame(['A head failed; it backs off alone.', '6'], [$errors[0][0], $errors[0][1]['change']]);
    }

    public function testAHeadThatFailsOnEveryTryWaitsTwiceAsLongAfterEachFailure(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('6', self::UNREADABLE, '2026-11-02T09:00:00Z'));
        $this->tick();
        $this->clock->modify('+60 seconds');
        $this->tick();

        $this->clock->modify('+119 seconds');
        $this->tick();

        self::assertCount(2, $this->checks->asked);
        self::assertSame(['2026-11-02T10:01:00+00:00', '2026-11-02T10:03:00+00:00'], array_column($this->ledger->payloads(), 'retry_at'));
    }

    public function testAHeadThatFailsFourTimesInARowGoesToTheMaintainerAgentOnce(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('6', self::UNREADABLE, '2026-11-02T09:00:00Z'));

        $this->tickEvery('+20 minutes', 5);

        self::assertSame([...array_fill(0, 3, LedgerEventKind::HeadFailed), LedgerEventKind::HeadHandedOver, LedgerEventKind::HeadFailed], $this->ledger->kinds());
        self::assertSame(4, $this->ledger->payloads()[3]['failures']);
    }

    public function testAHeadThatKeepsFailingWaitsAtMostHalfAnHourForItsNextTry(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('6', self::UNREADABLE, '2026-11-02T09:00:00Z'));

        $this->tickEvery('+1 hour', 6);

        self::assertCount(6, $this->checks->asked);
        self::assertSame('2026-11-02T15:30:00+00:00', $this->ledger->payloads()[5]['retry_at']);
    }

    public function testAHandedOverHeadWhoseFaultClearsStartsItsRoundWithoutItsPullRequestMoving(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->commands->whileStarting = static function (): void {
            throw new RuntimeException('commit not fetched yet');
        };
        $this->tickEvery('+20 minutes', 4);
        $this->commands->whileStarting = null;

        $this->tickEvery('+30 minutes', 1);

        self::assertSame(LedgerEventKind::RoundQueued, array_last($this->ledger->kinds()));
    }

    public function testAHeadThatFailsThreeTimesInARowIsStillTried(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('6', self::UNREADABLE, '2026-11-02T09:00:00Z'));

        $this->tickEvery('+20 minutes', 3);

        self::assertNotContains(LedgerEventKind::HeadHandedOver, $this->ledger->kinds());
        self::assertSame(1, $this->entities->getRepository(PendingHead::class)->count([]));
    }

    public function testAHeadHandedOverIsTriedAgainOnceItsPullRequestMoves(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('6', self::UNREADABLE, '2026-11-02T09:00:00Z'));
        $this->tickEvery('+20 minutes', 4);
        $this->listing->opens('alpha', RecordedForge::change('6', self::GREEN, '2026-11-02T12:00:00Z'));

        $this->tick();

        self::assertCount(1, $this->commands->started);
    }

    public function testAFailureTheLedgerCannotRecordFailsTheTickAndLeavesTheHeadDue(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('6', self::UNREADABLE, '2026-11-02T09:00:00Z'));
        $this->useLedger(new InMemoryLedger(0));
        $this->tickExpectingFailure();
        $this->useLedger(new InMemoryLedger());

        $this->tick();

        self::assertCount(2, $this->checks->asked);
        self::assertSame([LedgerEventKind::HeadFailed], $this->ledger->kinds());
    }

    public function testAHeadThatMovesDuringARoundMakesThatRoundsVerdictsStaleAndStoresIt(): void
    {
        $this->startRoundOnGreenHead();
        $this->queries->move = new HeadMove(HeadMoveKind::Commits, new Paths('src/Feature.php'));
        $this->listing->opens('alpha', RecordedForge::change('7', self::NEXT_GREEN, '2026-11-02T10:05:00Z'));

        $this->tick();

        self::assertSame([LedgerEventKind::RoundQueued, LedgerEventKind::VerdictsStale, LedgerEventKind::RoundQueued], $this->ledger->kinds());
        self::assertSame('round-1', $this->queries->asked[0]->roundId);
        self::assertTrue($this->storedStale(self::GREEN));
    }

    public function testAStaleRoundIsRecordedOnceWhileTheMovedHeadIsReadAgain(): void
    {
        $this->startRoundOnGreenHead();
        $this->queries->move = new HeadMove(HeadMoveKind::Rewritten, new Paths());
        $this->listing->opens('alpha', RecordedForge::change('7', self::PENDING, '2026-11-02T10:05:00Z'));
        $this->tick();

        $this->clock->modify('+61 seconds');
        $this->tick();

        self::assertSame([LedgerEventKind::RoundQueued, LedgerEventKind::HeadPending, LedgerEventKind::VerdictsStale, LedgerEventKind::HeadPending], $this->ledger->kinds());
    }

    // One shared connection, so the push's own writes roll back with the round; the newer head's survival is checked apart.
    public function testAHeadPushedWhileItsRoundIsStartingKeepsTheStaleAdmissionFromCommittingThatRound(): void
    {
        $this->queries->move = new HeadMove(HeadMoveKind::Commits, new Paths('src/Feature.php'));
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->commands->whileStarting = function (): void {
            $this->commands->whileStarting = null;
            $this->listing->opens('alpha', RecordedForge::change('7', self::PENDING, '2026-11-02T10:05:00Z'));
            $this->tick();
        };

        $this->tick();

        self::assertSame([], $this->ledger->kinds(), 'No queued line for the round that could not commit.');
        self::assertSame(['round-1'], array_column($this->commands->discarded, 'roundId'));
        self::assertSame(0, $this->entities->getRepository(StartedRound::class)->count([]));
    }

    public function testAHeadThatMovesOnlyInDocumentationLeavesTheVerdictsStanding(): void
    {
        $this->startRoundOnGreenHead();
        $this->queries->move = new HeadMove(HeadMoveKind::Commits, new Paths('docs/feature.md'));
        $this->listing->opens('alpha', RecordedForge::change('7', self::NEXT_GREEN, '2026-11-02T10:05:00Z'));

        $this->tick();

        self::assertNotContains(LedgerEventKind::VerdictsStale, $this->ledger->kinds());
        self::assertFalse($this->storedStale(self::GREEN));
    }

    public function testAMovedHeadWithPendingCiMakesTheVerdictsStaleButStartsNoNewRound(): void
    {
        $this->startRoundOnGreenHead();
        $this->queries->move = new HeadMove(HeadMoveKind::Rewritten, new Paths());
        $this->listing->opens('alpha', RecordedForge::change('7', self::PENDING, '2026-11-02T10:05:00Z'));

        $this->tick();

        self::assertSame([LedgerEventKind::RoundQueued, LedgerEventKind::HeadPending, LedgerEventKind::VerdictsStale], $this->ledger->kinds());
        self::assertCount(1, $this->commands->started);
    }

    public function testAMovedHeadNotFetchedYetIsStillRecordedPendingAndWaitsItsInterval(): void
    {
        $this->startRoundOnGreenHead();
        $this->queries->fetched = false;
        $this->listing->opens('alpha', RecordedForge::change('7', self::PENDING, '2026-11-02T10:05:00Z'));
        $this->tick();

        $this->clock->modify('+59 seconds');
        $this->tick();

        self::assertSame([LedgerEventKind::RoundQueued, LedgerEventKind::HeadPending, LedgerEventKind::HeadFailed], $this->ledger->kinds());
        self::assertCount(2, $this->checks->asked);
    }

    public function testAMovedHeadNotFetchedYetIsStillRecordedRedAndStaysQueuedForItsNextTry(): void
    {
        $this->startRoundOnGreenHead();
        $this->queries->fetched = false;
        $this->listing->opens('alpha', RecordedForge::change('7', self::RED, '2026-11-02T10:05:00Z'));

        $this->tick();

        self::assertSame([LedgerEventKind::RoundQueued, LedgerEventKind::HeadRed, LedgerEventKind::HeadFailed], $this->ledger->kinds());
        self::assertSame(1, $this->entities->getRepository(PendingHead::class)->count([]));
    }

    public function testARedHeadIsRecordedWithItsHeadAndNoCiLogText(): void
    {
        $this->startRoundOnGreenHead();
        $this->listing->opens('alpha', RecordedForge::change('7', self::RED, '2026-11-02T10:05:00Z'));

        $this->tick();

        $redKeys = [];
        $redHeads = [];
        foreach ($this->ledger->kinds() as $index => $kind) {
            if (LedgerEventKind::HeadRed === $kind) {
                $redKeys[] = array_keys($this->ledger->payloads()[$index]);
                $redHeads[] = $this->ledger->payloads()[$index]['head'];
            }
        }

        self::assertSame([['project', 'change', 'head', 'read_again_at']], $redKeys);
        self::assertSame([str_repeat(self::RED, 40)], $redHeads);
    }

    public function testARedMovedHeadIsCheckedAgainForStaleVerdictsOnceItsCommitArrives(): void
    {
        $this->startRoundOnGreenHead();
        $this->queries->fetched = false;
        $this->queries->move = new HeadMove(HeadMoveKind::Rewritten, new Paths());
        $this->listing->opens('alpha', RecordedForge::change('7', self::RED, '2026-11-02T10:05:00Z'));
        $this->tick();
        $this->queries->fetched = true;

        $this->clock->modify('+61 seconds');
        $this->tick();

        self::assertTrue($this->storedStale(self::GREEN));
        self::assertSame(1, $this->entities->getRepository(PendingHead::class)->count([]));
    }

    public function testARedHeadWhoseStaleCheckSucceedsStaysScheduledForItsNextRead(): void
    {
        $this->startRoundOnGreenHead();
        $this->listing->opens('alpha', RecordedForge::change('7', self::RED, '2026-11-02T10:05:00Z'));

        $this->tick();
        $this->tick();

        self::assertSame([LedgerEventKind::RoundQueued, LedgerEventKind::HeadRed, LedgerEventKind::VerdictsStale], $this->ledger->kinds());
        self::assertSame(1, $this->entities->getRepository(PendingHead::class)->count([]));
    }

    // The lane here cannot count failed jobs, so its red entry for the commit stays until the green rerun's offer refreshes it.
    public function testARedHeadWhoseCiIsRerunGreenOnTheSameCommitStartsARoundAtItsNextReadAgainTime(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::RED, '2026-11-02T09:00:00Z'));
        $this->tick();
        $this->checks->recordAgain(str_repeat(self::RED, 40), 'red-rerun-green');

        $this->clock->modify('+59 seconds');
        $this->tick();
        $startedBeforeItsTime = count($this->commands->started);
        $this->clock->modify('+1 second');
        $this->tick();

        self::assertSame(0, $startedBeforeItsTime);
        self::assertCount(1, $this->commands->started);
        self::assertSame([LedgerEventKind::HeadRed, LedgerEventKind::RoundQueued], $this->ledger->kinds());
        self::assertSame([str_repeat(self::RED, 40), str_repeat(self::RED, 40)], $this->checks->asked);
    }

    public function testAHeadThatStaysRedIsReadEveryIntervalAndWritesOneRedLine(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::RED, '2026-11-02T09:00:00Z'));

        $this->tickEvery('+60 seconds', 3);

        self::assertSame([], $this->commands->started);
        self::assertCount(3, $this->checks->asked);
        self::assertSame([LedgerEventKind::HeadRed], $this->ledger->kinds());
    }

    public function testARedHeadWhoseRerunIsCancelledWritesOneCancelledLineWhileItIsReadEveryInterval(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::RED, '2026-11-02T09:00:00Z'));
        $this->tick();
        $this->checks->recordAgain(str_repeat(self::RED, 40), 'red-rerun-cancelled');
        $this->clock->modify('+60 seconds');

        $this->tickEvery('+60 seconds', 3);

        self::assertSame([], $this->commands->started);
        self::assertCount(4, $this->checks->asked);
        self::assertSame([LedgerEventKind::HeadRed, LedgerEventKind::HeadRed], $this->ledger->kinds());
        self::assertSame([null, 'ci_cancelled'], array_map(static fn (array $payload): mixed => $payload['cause'] ?? null, $this->ledger->payloads()));
    }

    public function testAnUnreplacedCancellationPublishesAFailedStatusOnTheExactHeadBesideItsCancelledLine(): void
    {
        $this->checks->recordAgain(str_repeat(self::RED, 40), 'red-rerun-cancelled');
        $this->listing->opens('alpha', RecordedForge::change('7', self::RED, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame([['7', str_repeat(self::RED, 40), HeadStatus::Failure, 'The CI run was cancelled and no newer run replaced it.']], $this->publishedStatuses());
        self::assertSame([LedgerEventKind::HeadRed], $this->ledger->kinds());
    }

    public function testACancelledHeadWhoseStatusTheForgeTookIsPublishedOnceWhileItsCiIsReadEveryInterval(): void
    {
        $this->checks->recordAgain(str_repeat(self::RED, 40), 'red-rerun-cancelled');
        $this->listing->opens('alpha', RecordedForge::change('7', self::RED, '2026-11-02T09:00:00Z'));

        $this->tickEvery('+60 seconds', 3);

        self::assertCount(3, $this->checks->asked);
        self::assertCount(1, $this->publishedStatuses());
    }

    public function testACancelledHeadWhoseStatusTheForgeRefusedGetsItOnTheNextTickOverAnUnchangedListing(): void
    {
        $this->checks->recordAgain(str_repeat(self::RED, 40), 'red-rerun-cancelled');
        $this->listing->opens('alpha', RecordedForge::change('7', self::RED, '2026-11-02T09:00:00Z'));
        $this->forgeWrites->refuses = true;
        $this->tick();
        $this->forgeWrites->refuses = false;

        $this->clock->modify('+61 seconds');
        $this->tick();

        self::assertCount(1, $this->publishedStatuses());
        self::assertSame([LedgerEventKind::HeadRed], $this->ledger->kinds(), 'The cancelled line is written once, and the refusal writes no failure.');
    }

    public function testARefusedCancelledStatusStillLetsTheHeadsRedLineAndItsLaneMarkClearingHappen(): void
    {
        $this->queueGreenHeadWhileTheForgeIsPaused();
        $this->markFinishedWhileTheLaneLockIsHeld();
        $this->checks->recordAgain(str_repeat(self::GREEN, 40), 'green-rerun-cancelled');
        $this->forgeWrites->refuses = true;

        $this->tick();

        self::assertSame([LedgerEventKind::HeadRed], $this->ledger->kinds());
        self::assertLessThanOrEqual($this->clock->now(), $this->queuedInTheReviewLane('7')->lookAgainAt);
    }

    public function testARefusedCancelledStatusIsLoggedAndStartsNoFailureBackOff(): void
    {
        $this->checks->recordAgain(str_repeat(self::RED, 40), 'red-rerun-cancelled');
        $this->listing->opens('alpha', RecordedForge::change('7', self::RED, '2026-11-02T09:00:00Z'));
        $this->forgeWrites->refuses = true;

        $this->tickEvery('+60 seconds', 3);

        self::assertSame([], new DoctrineHolds($this->entities, $this->clock)->sharedInEffect());
        self::assertNotContains(LedgerEventKind::HeadFailed, $this->ledger->kinds());
        self::assertCount(3, array_filter($this->logger->logged, static fn (array $record): bool => str_contains($record[0], 'cancelled intakt/review status')));
    }

    public function testAPublishedCancelledStatusIsNotSentAgainAfterARefusalWasRetried(): void
    {
        $this->checks->recordAgain(str_repeat(self::RED, 40), 'red-rerun-cancelled');
        $this->listing->opens('alpha', RecordedForge::change('7', self::RED, '2026-11-02T09:00:00Z'));
        $this->forgeWrites->refuses = true;
        $this->tick();
        $this->forgeWrites->refuses = false;

        $this->tickEvery('+61 seconds', 3);

        self::assertCount(1, $this->publishedStatuses());
    }

    public function testACancellationAfterAFailedRunOnTheSameHeadGetsAStatusThoughTheEarlierCancellationsStatusWasTaken(): void
    {
        $this->checks->recordAgain(str_repeat(self::RED, 40), 'red-rerun-cancelled');
        $this->listing->opens('alpha', RecordedForge::change('7', self::RED, '2026-11-02T09:00:00Z'));
        $this->tick();
        $this->checks->recordAgain(str_repeat(self::RED, 40), 'red');
        $this->clock->modify('+61 seconds');
        $this->tick();
        $this->checks->recordAgain(str_repeat(self::RED, 40), 'red-rerun-cancelled');
        $this->clock->modify('+61 seconds');

        $this->tickEvery('+61 seconds', 2);

        self::assertSame([LedgerEventKind::HeadRed, LedgerEventKind::HeadRed, LedgerEventKind::HeadRed], $this->ledger->kinds());
        self::assertCount(2, $this->publishedStatuses());
    }

    public function testACancelledHeadWhoseCancelledLineWasRecordedBeforeAnyStatusWasPublishedGetsItsFirstStatus(): void
    {
        $this->checks->recordAgain(str_repeat(self::RED, 40), 'red-rerun-cancelled');
        $head = RecordedForge::change('7', self::RED, '2026-11-02T09:00:00Z');
        // As a release without the status wrote it, so only the record of a taken status may end the retries.
        new WatcherLedger($this->ledger)->headDecided('alpha', new HeadDecision($head, HeadAdmission::CiCancelled, $this->clock->now()));
        $this->listing->opens('alpha', $head);
        $this->clock->modify('+61 seconds');

        $this->tick();

        self::assertSame([['7', str_repeat(self::RED, 40), HeadStatus::Failure, 'The CI run was cancelled and no newer run replaced it.']], $this->publishedStatuses());
        self::assertSame([LedgerEventKind::HeadRed], $this->ledger->kinds());
    }

    public function testACancelledHeadWhoseStaleCheckThrowsStillGetsExactlyOneStatus(): void
    {
        $this->startRoundOnGreenHead();
        $this->queries->fetched = false;
        $this->checks->recordAgain(str_repeat(self::RED, 40), 'red-rerun-cancelled');
        $this->listing->opens('alpha', RecordedForge::change('7', self::RED, '2026-11-02T10:05:00Z'));

        $this->tick();

        self::assertSame([['7', str_repeat(self::RED, 40), HeadStatus::Failure, 'The CI run was cancelled and no newer run replaced it.']], $this->publishedStatuses());
        self::assertSame([LedgerEventKind::RoundQueued, LedgerEventKind::HeadRed, LedgerEventKind::HeadFailed], $this->ledger->kinds(), 'The stale check threw after the status was taken.');
    }

    public function testACancelledRunThatANewerRunOfTheSameOriginReplacedPublishesNoStatus(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('5', self::NEXT_GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame([], $this->publishedStatuses());
        self::assertCount(1, $this->commands->started);
    }

    public function testACancelledHeadThatAPushMovedOnRightAfterItsCiReadPublishesNoStatus(): void
    {
        $this->checks->recordAgain(str_repeat(self::RED, 40), 'red-rerun-cancelled');
        $this->listing->opens('alpha', RecordedForge::change('7', self::RED, '2026-11-02T09:00:00Z'));
        $this->watcherChecks = new PushDuringCiRead($this->checks, fn () => $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T10:00:00Z')));
        $this->handler = $this->handler();

        $this->tick();

        self::assertSame([], $this->publishedStatuses());
        self::assertSame([LedgerEventKind::HeadPending], $this->ledger->kinds(), 'The moved head waits for the next listing.');
    }

    public function testACancelledHeadOfALiveProjectThatWasNotHandedToIntaktGetsItsCancelledLineButNoStatus(): void
    {
        $this->mode = 'live';
        $this->handler = $this->handler();
        $this->checks->recordAgain(str_repeat(self::RED, 40), 'red-rerun-cancelled');
        $this->listing->opens('alpha', RecordedForge::change('7', self::RED, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame([], $this->publishedStatuses());
        self::assertSame([LedgerEventKind::HeadRed], $this->ledger->kinds());
    }

    public function testARedHeadWhoseSettlingFailedWritesItsRedLineAgainOnItsNextRead(): void
    {
        $this->startRoundOnGreenHead();
        $this->queries->fetched = false;
        $this->listing->opens('alpha', RecordedForge::change('7', self::RED, '2026-11-02T10:05:00Z'));
        $this->tick();
        $this->queries->fetched = true;

        $this->clock->modify('+61 seconds');
        $this->tick();

        self::assertSame([LedgerEventKind::RoundQueued, LedgerEventKind::HeadRed, LedgerEventKind::HeadFailed, LedgerEventKind::HeadRed, LedgerEventKind::VerdictsStale], $this->ledger->kinds());
    }

    public function testAStaleLineTheLedgerCouldNotTakeIsRecordedByALaterTick(): void
    {
        $this->startRoundOnGreenHead();
        $this->queries->move = new HeadMove(HeadMoveKind::Rewritten, new Paths());
        $this->listing->opens('alpha', RecordedForge::change('7', self::NEXT_GREEN, '2026-11-02T10:05:00Z'));
        $this->useLedger(new InMemoryLedger(0));
        $this->tickExpectingFailure();
        $this->useLedger(new InMemoryLedger());

        $this->tick();

        self::assertSame([LedgerEventKind::VerdictsStale, LedgerEventKind::RoundQueued], $this->ledger->kinds());
        self::assertTrue($this->storedStale(self::GREEN));
    }

    public function testAStaleRoundWhoseLineWasRecordedIsNotRecordedAgainByALaterMove(): void
    {
        $this->startRoundOnGreenHead();
        $this->queries->move = new HeadMove(HeadMoveKind::Rewritten, new Paths());
        $this->listing->opens('alpha', RecordedForge::change('7', self::PENDING, '2026-11-02T10:05:00Z'));
        $this->tick();
        $this->listing->opens('alpha', RecordedForge::change('7', self::RED, '2026-11-02T10:06:00Z'));

        $this->tick();

        self::assertSame([LedgerEventKind::RoundQueued, LedgerEventKind::HeadPending, LedgerEventKind::VerdictsStale, LedgerEventKind::HeadRed], $this->ledger->kinds());
    }

    public function testAPullRequestClosedWhileItsHeadWaitsIsNoLongerReadAgain(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->tick();
        $this->listing->opens('alpha', RecordedForge::change('2', self::GREEN, '2026-11-02T09:30:00Z'));
        $this->clock->modify('+61 seconds');

        $this->tick();
        $this->clock->modify('+61 seconds');
        $this->tick();

        self::assertCount(2, $this->checks->asked);
        self::assertSame(0, $this->entities->getRepository(PendingHead::class)->count([]));
    }

    public function testAClosedPullRequestsHeadLeavesTheReviewLane(): void
    {
        $this->pushedHeads()->queue('beta', new ChangeId('1'), new CommitId(str_repeat(self::PENDING, 40)));
        $this->listing->opens('alpha', RecordedForge::change('1', self::GREEN, '2026-11-02T09:00:00Z'), RecordedForge::change('2', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->tickWhileTheLaneLockIsHeld();
        self::assertFalse(new ReviewCap(1)->admitsABuildBeside($this->reviewLaneHeads()->waits()), 'The finished head holds the cap before its pull request closes.');
        $this->listing->opens('alpha', RecordedForge::change('2', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->clock->modify('+61 seconds');

        $this->tick();

        self::assertNull($this->reviewLaneHeads()->queued('alpha', new ChangeId('1')));
        self::assertSame(['alpha' => ['2'], 'beta' => ['1']], [
            'alpha' => $this->entities->getConnection()->fetchFirstColumn("SELECT change_id FROM review_lane_head WHERE project = 'alpha'"),
            'beta' => $this->entities->getConnection()->fetchFirstColumn("SELECT change_id FROM review_lane_head WHERE project = 'beta'"),
        ]);
        self::assertTrue(new ReviewCap(1)->admitsABuildBeside($this->reviewLaneHeads()->waits()), 'The closure frees the cap.');
    }

    public function testAListingReleasesClosedChangesFromLanding(): void
    {
        $open = RecordedForge::change('2', self::PENDING, '2026-11-02T09:00:00Z');
        $seen = fn (): array => $this->entities->getConnection()->fetchFirstColumn('SELECT change_ref FROM watcher_seen_change');
        $this->listing->opens('alpha', $open);
        $refusal = $this->createMock(LandingQueue::class);
        $refusal->expects(self::once())->method('releaseClosed')->with('alpha', [$open])->willReturnCallback(static function () use ($seen): never {
            self::assertSame(['2'], $seen());

            throw LandingNotChanged::of('alpha', new RuntimeException('refused'));
        });
        $this->reviewLane = $this->pushedHeads($refusal);
        $this->handler = $this->handler();

        $this->tick();
        self::assertSame([], $seen());
        $retry = $this->createMock(LandingQueue::class);
        $retry->expects(self::once())->method('releaseClosed')->with('alpha', [$open]);
        $this->reviewLane = $this->pushedHeads($retry);
        $this->handler = $this->handler();
        $this->tick();

        self::assertSame(['2'], $seen());
    }

    // Listed twice, because a repeated listing of the recognized commit must leave the same holder in place.
    public function testAListingOfTheLandingTurnsPreparedMergeKeepsTheRoundWithoutAStaleVerdictOrAnotherRound(): void
    {
        $this->startRoundOnGreenHead();
        $slots = $this->greenHeadOfSevenHoldingTheLandingSlot();
        self::assertTrue($slots->keepPreparedMerge('alpha', 1, str_repeat(self::PENDING, 40)));
        $this->queries->move = new HeadMove(HeadMoveKind::Rewritten, new Paths());
        $this->listing->opens('alpha', RecordedForge::change('7', self::PENDING, '2026-11-02T10:05:00Z'));

        $this->tick();
        $this->clock->modify('+61 seconds');
        $this->tick();

        self::assertSame([LedgerEventKind::RoundQueued], $this->ledger->kinds());
        self::assertSame([0, false], [$this->entities->getRepository(PendingHead::class)->count([]), $this->storedStale(self::GREEN)]);
        self::assertNotSame(str_repeat(self::PENDING, 40), $this->reviewLaneHeads()->queued('alpha', new ChangeId('7'))?->head);
        self::assertSame(['7', 1], [$slots->holderOf('alpha')?->change, $slots->holderOf('alpha')?->turn]);
    }

    // Listed during the turn, because only then has the listing already taken the merge for seen and queued when its CI fails.
    public function testAMergeListedDuringItsTurnIsReviewedOnceTheTurnEndsWithoutLandingIt(): void
    {
        $this->startRoundOnGreenHead();
        $slots = $this->greenHeadOfSevenHoldingTheLandingSlot();
        $merged = str_repeat(self::PENDING, 40);
        self::assertTrue($slots->keepPreparedMerge('alpha', 1, $merged));
        $this->queries->move = new HeadMove(HeadMoveKind::Rewritten, new Paths());
        $this->listing->opens('alpha', RecordedForge::change('7', self::PENDING, '2026-11-02T10:05:00Z'));
        $this->tick();
        self::assertSame(0, $this->entities->getRepository(PendingHead::class)->count([]));
        $holder = $slots->holderOf('alpha');
        self::assertNotNull($holder);

        self::assertTrue(new LandingTurns($slots, LedgerLandingOrder::over($this->sqliteLedger()), $this->sqliteLedger(), $this->busOfUnlandedMerges(), $this->clock, $this->landingLocks())->releaseTurn($holder, LandingRelease::MergedHeadCiFailed));
        $this->tick();

        self::assertSame([LedgerEventKind::RoundQueued, LedgerEventKind::HeadPending, LedgerEventKind::VerdictsStale], $this->ledger->kinds());
        self::assertSame([1, $merged], [$this->entities->getRepository(PendingHead::class)->count([]), $this->reviewLaneHeads()->queued('alpha', new ChangeId('7'))?->head]);
    }

    public function testAMergeFirstListedAfterItsTurnWhoseRoundStartedIsNotSentBackByALateFirstMessage(): void
    {
        $this->endTheLandingTurnOf($this->landingTurnWithAGreenMerge());
        $this->listing->opens('alpha', RecordedForge::change('7', self::NEXT_GREEN, '2026-11-02T10:05:00Z'));
        $this->tick();

        $this->deliverTheUnlandedMerge();

        $this->assertTheReviewLaneKeepsItsAnswerOnTheMerge();
    }

    // The edit after the turn is what makes the merge a pending head, because an unchanged listing names no head.
    public function testAMergeListedDuringItsTurnAndAgainAfterAnEditIsNotSentBackByALateFirstMessage(): void
    {
        $slots = $this->landingTurnWithAGreenMerge();
        $this->listing->opens('alpha', RecordedForge::change('7', self::NEXT_GREEN, '2026-11-02T10:05:00Z'));
        $this->tick();
        self::assertCount(1, $this->commands->started, 'The listing during the turn starts no round.');
        $this->endTheLandingTurnOf($slots);
        $this->listing->opens('alpha', RecordedForge::change('7', self::NEXT_GREEN, '2026-11-02T10:06:00Z'));
        $this->tick();

        $this->deliverTheUnlandedMerge();

        $this->assertTheReviewLaneKeepsItsAnswerOnTheMerge();
    }

    public function testAMessageThatFoundNoListedMergeChangesNothingWhenItIsDeliveredAgainAfterTheRoundStarted(): void
    {
        $this->endTheLandingTurnOf($this->landingTurnWithAGreenMerge());
        $this->deliverTheUnlandedMerge();
        $this->listing->opens('alpha', RecordedForge::change('7', self::NEXT_GREEN, '2026-11-02T10:05:00Z'));
        $this->tick();

        $this->deliverTheUnlandedMerge();

        $this->assertTheReviewLaneKeepsItsAnswerOnTheMerge();
    }

    // The lane is read before the message arrives, because a merge the message sent back would hide that the listing alone must queue it.
    #[DataProvider('ciThatStartsNoRound')]
    public function testAMergeListedAgainWithALaterTimeAfterItsTurnReachesTheReviewLaneWithoutTheMessage(string $merge, string $ci): void
    {
        $this->checks->recordAgain(str_repeat($merge, 40), $ci);
        $slots = $this->landingTurnWithMerge($merge);
        $this->listing->opens('alpha', RecordedForge::change('7', $merge, '2026-11-02T10:05:00Z'));
        $this->tick();
        self::assertSame([[], []], $this->laneAndPendingHeadsOfSeven());
        $this->endTheLandingTurnOf($slots);
        $this->listing->opens('alpha', RecordedForge::change('7', $merge, '2026-11-02T10:06:00Z'));
        $this->tick();
        $queued = [[str_repeat($merge, 40)], [str_repeat($merge, 40)]];
        self::assertSame($queued, $this->laneAndPendingHeadsOfSeven());

        $this->deliverTheUnlandedMerge($merge);

        self::assertSame([$queued, str_repeat($merge, 40)], [$this->laneAndPendingHeadsOfSeven(), $this->acknowledgedHeadOfSeven()]);
        $this->tick();
        self::assertSame($queued, $this->laneAndPendingHeadsOfSeven());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function ciThatStartsNoRound(): iterable
    {
        yield 'failed CI' => [self::RED, 'red'];
        // The recording holds only runs of another commit, because a merge whose CI never started has none of its own.
        yield 'no CI run yet' => [self::NEXT_GREEN, 'green'];
    }

    public function testAMergeListedAgainWithALaterTimeDuringItsTurnStaysWithLandingAndIsSentBackOnce(): void
    {
        $slots = $this->landingTurnWithMerge(self::PENDING);
        $this->listing->opens('alpha', RecordedForge::change('7', self::PENDING, '2026-11-02T10:05:00Z'));
        $this->tick();
        $this->listing->opens('alpha', RecordedForge::change('7', self::PENDING, '2026-11-02T10:06:00Z'));
        $this->tick();
        self::assertSame([[], []], $this->laneAndPendingHeadsOfSeven());
        $this->endTheLandingTurnOf($slots);
        $merged = str_repeat(self::PENDING, 40);

        $this->deliverTheUnlandedMerge(self::PENDING);
        self::assertSame([[[], [$merged]], null], [$this->laneAndPendingHeadsOfSeven(), $this->acknowledgedHeadOfSeven()]);
        $this->tick();
        $this->deliverTheUnlandedMerge(self::PENDING);

        self::assertSame([[[$merged], [$merged]], $merged], [$this->laneAndPendingHeadsOfSeven(), $this->acknowledgedHeadOfSeven()]);
    }

    // Forced before the landing records its merge, because a commit the turn has not recorded is a new head even when it later turns out to be that merge.
    public function testAListingOfTheMergeBeforeTheLandingRecordsItEndsTheTurnAndQueuesTheHeadForReview(): void
    {
        $this->startRoundOnGreenHead();
        $slots = $this->greenHeadOfSevenHoldingTheLandingSlot();
        $this->queries->move = new HeadMove(HeadMoveKind::Rewritten, new Paths());
        $this->listing->opens('alpha', RecordedForge::change('7', self::PENDING, '2026-11-02T10:05:00Z'));

        $this->tick();

        self::assertFalse($slots->keepPreparedMerge('alpha', 1, str_repeat(self::PENDING, 40)));
        self::assertSame([LedgerEventKind::RoundQueued, LedgerEventKind::HeadPending, LedgerEventKind::VerdictsStale], $this->ledger->kinds());
        self::assertSame([1, null], [$this->entities->getRepository(PendingHead::class)->count([]), $slots->holderOf('alpha')]);
    }

    public function testAListingOfAnotherCommitThanThePreparedMergeEndsTheTurnAndReviewsTheHeadAsUsual(): void
    {
        $this->startRoundOnGreenHead();
        $slots = $this->greenHeadOfSevenHoldingTheLandingSlot();
        self::assertTrue($slots->keepPreparedMerge('alpha', 1, str_repeat(self::PENDING, 40)));
        $this->queries->move = new HeadMove(HeadMoveKind::Rewritten, new Paths());
        $this->listing->opens('alpha', RecordedForge::change('7', self::RED, '2026-11-02T10:05:00Z'));

        $this->tick();

        self::assertSame([LedgerEventKind::RoundQueued, LedgerEventKind::HeadRed, LedgerEventKind::VerdictsStale], $this->ledger->kinds());
        self::assertNull($slots->holderOf('alpha'));
    }

    public function testAFailedRemovalOfClosedEntriesBringsTheListingBackAndTheNextTickRemovesThemAgain(): void
    {
        $this->pushedHeads()->queue('alpha', new ChangeId('1'), new CommitId(str_repeat(self::PENDING, 40)));
        $failing = self::createStub(ClosedChangeCleanup::class);
        $failing->method('forgetClosed')->willThrowException(WatcherEventNotRecorded::for('closed', 'the lane cannot delete'));
        $this->closedHeads = $failing;
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('2', self::PENDING, '2026-11-02T09:00:00Z'));

        $this->tickExpectingFailure();
        $afterFailure = [$this->entities->getRepository(PendingHead::class)->count([]), $this->reviewLaneHeads()->queued('alpha', new ChangeId('1')) instanceof ReviewLaneHead];
        $this->closedHeads = null;
        $this->handler = $this->handler();

        $this->tick();

        self::assertSame([[0, true], false], [$afterFailure, $this->reviewLaneHeads()->queued('alpha', new ChangeId('1')) instanceof ReviewLaneHead]);
    }

    public function testAFailedHeadWhosePullRequestClosesIsForgottenInTheLedger(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('6', self::UNREADABLE, '2026-11-02T09:00:00Z'));
        $this->tick();
        $this->listing->opens('alpha', RecordedForge::change('2', self::GREEN, '2026-11-02T09:30:00Z'));

        $this->tick();

        self::assertSame([LedgerEventKind::HeadFailed, LedgerEventKind::HeadForgotten, LedgerEventKind::RoundQueued], $this->ledger->kinds());
        self::assertSame(['project' => 'alpha', 'change' => '6', 'head' => str_repeat(self::UNREADABLE, 40)], $this->ledger->payloads()[1]);
        self::assertSame(0, $this->entities->getRepository(PendingHead::class)->count(['change' => '6']));
    }

    public function testAForgottenHeadTheLedgerCannotRecordKeepsItsRowAndTheListingForTheNextTick(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->tick();
        $this->listing->opens('alpha');
        $this->useLedger(new InMemoryLedger(0));
        $this->tickExpectingFailure();
        $this->useLedger(new InMemoryLedger());

        $this->tick();

        self::assertSame([LedgerEventKind::HeadForgotten], $this->ledger->kinds());
        self::assertSame(0, $this->entities->getRepository(PendingHead::class)->count([]));
    }

    public function testAPullRequestStillOpenKeepsItsWaitingHeadWhenAnotherPullRequestChanges(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->tick();
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'), RecordedForge::change('2', self::GREEN, '2026-11-02T09:30:00Z'));

        $this->tick();

        self::assertSame(1, $this->entities->getRepository(PendingHead::class)->count(['change' => '1']));
    }

    public function testARoundWhoseLedgerLineFailedIsRecordedByALaterTickWithoutASecondRound(): void
    {
        $this->useLedger(new InMemoryLedger(0));
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->tickExpectingFailure();
        $this->useLedger(new InMemoryLedger());

        $this->tick();

        self::assertCount(1, $this->commands->started);
        self::assertSame([LedgerEventKind::RoundQueued], $this->ledger->kinds());
        self::assertSame('7', $this->ledger->payloads()[0]['change']);
    }

    public function testARoundsLedgerLineIsRecordedOnlyOnceOverLaterTicks(): void
    {
        $this->startRoundOnGreenHead();

        $this->tick();
        $this->tick();

        self::assertSame([LedgerEventKind::RoundQueued], $this->ledger->kinds());
    }

    public function testATickOverOnePendingAndOneGreenPullRequestRecordsEachInTheLedger(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'), RecordedForge::change('2', self::GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame([LedgerEventKind::RoundQueued, LedgerEventKind::HeadPending], $this->ledger->kinds());
        self::assertSame('2', $this->ledger->payloads()[0]['change']);
        self::assertSame('1', $this->ledger->payloads()[1]['change']);
    }

    public function testAHeadThatReturnsToAnEarlierHeadWhoseRoundIsStaleStartsAFreshRound(): void
    {
        $this->moveFromGreenToNextGreenAndBack();

        self::assertSame([LedgerEventKind::RoundQueued, LedgerEventKind::VerdictsStale, LedgerEventKind::RoundQueued, LedgerEventKind::RoundQueued], $this->ledger->kinds());
        self::assertCount(3, $this->commands->started);
        self::assertFalse($this->storedStale(self::GREEN));
    }

    public function testARoundRestartedOnAReturningHeadIsReportedStaleAgainWhenTheHeadMovesAwayOnceMore(): void
    {
        $this->moveFromGreenToNextGreenAndBack();
        $this->listing->opens('alpha', RecordedForge::change('7', self::NEXT_GREEN, '2026-11-02T10:15:00Z'));

        $this->tick();

        self::assertSame(LedgerEventKind::VerdictsStale, $this->ledger->kinds()[4]);
        self::assertTrue($this->storedStale(self::GREEN));
    }

    public function testAHeadThatReturnsToAnEarlierHeadWhoseRoundStandsStartsNoSecondRound(): void
    {
        $this->startRoundOnGreenHead();
        $this->queries->move = new HeadMove(HeadMoveKind::Commits, new Paths('docs/feature.md'));
        $this->listing->opens('alpha', RecordedForge::change('7', self::NEXT_GREEN, '2026-11-02T10:05:00Z'));
        $this->tick();
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T10:10:00Z'));

        $this->tick();

        self::assertCount(2, $this->commands->started);
    }

    public function testAGreenHeadIsBootedWithMainsHarnessBeforeItsRoundStarts(): void
    {
        $bootedBeforeTheStart = [];
        $this->commands->whileStarting = function () use (&$bootedBeforeTheStart): void {
            $bootedBeforeTheStart = $this->queries->bootedHeads;
        };
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertCount(1, $bootedBeforeTheStart);
        self::assertSame(str_repeat(self::GREEN, 40), $bootedBeforeTheStart[0]->head->commit->hash);
        self::assertSame(str_repeat(self::BASE, 40), $bootedBeforeTheStart[0]->main->hash);
    }

    public function testATrustedHeadWhoseBootFetchFailsWaitsAndIsBootedOnTheNextTickBeforeItsRoundStarts(): void
    {
        $bootedBeforeTheStart = [];
        $this->commands->whileStarting = function () use (&$bootedBeforeTheStart): void {
            $bootedBeforeTheStart = $this->queries->bootedHeads;
        };
        $green = RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z');
        $this->listing->opens('alpha', $green);
        $this->queries->headFetchable = false;
        $this->tick();
        self::assertSame([], $this->commands->started);
        self::assertSame([LedgerEventKind::HeadPending], $this->ledger->kinds());
        self::assertSame(HeadPendingCause::HeadNotFetched->value, $this->ledger->payloads()[0]['cause']);
        $this->queries->headFetchable = true;

        $this->clock->modify('+61 seconds');
        $this->tick();

        self::assertCount(1, $this->commands->started);
        self::assertCount(1, $bootedBeforeTheStart);
        self::assertSame(str_repeat(self::GREEN, 40), $bootedBeforeTheStart[0]->head->commit->hash);
        self::assertSame([LedgerEventKind::HeadPending, LedgerEventKind::RoundQueued], $this->ledger->kinds());
        self::assertSame(0, new PendingHeads($this->entities, $this->clock)->failuresOf('alpha', $green));
    }

    public function testAnUntrustedAuthorsGreenHeadIsNeverBootedAndItsRoundStillStarts(): void
    {
        $this->authorTrusted = false;
        $this->queries->headBoot = BootOutcome::failed('The server did not start.');
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame([], $this->queries->bootedHeads);
        self::assertCount(1, $this->commands->started);
        self::assertSame([LedgerEventKind::HeadBootSkipped, LedgerEventKind::RoundQueued], $this->ledger->kinds());
        self::assertSame('boot_skipped_untrusted_author', $this->ledger->payloads()[0]['cause']);
    }

    public function testAnUntrustedAuthorsRoundStartsWithTheConfiguredInstructionAloneAndReadsNoTitle(): void
    {
        $this->authorTrusted = false;
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame('Review it.', $this->commands->started[0]->start->task);
        self::assertSame(0, $this->titleReads);
    }

    public function testAnUntrustedAuthorsRoundCarriesTheTrustNoticeReasonBesideAnUnchangedTask(): void
    {
        $this->authorTrusted = false;
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame(RequestedRound::UNCONFIRMED_TRUST, $this->commands->started[0]->start->round->publishedTextLeftOut);
        self::assertSame('Review it.', $this->commands->started[0]->start->task);
    }

    public function testARoundWhoseTrustCheckFailsCarriesTheSameTrustNoticeReason(): void
    {
        $this->trustCheckDown = true;
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame(RequestedRound::UNCONFIRMED_TRUST, $this->commands->started[0]->start->round->publishedTextLeftOut);
    }

    public function testATrustedAuthorsRoundCarriesNoTrustNoticeReason(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertNull($this->commands->started[0]->start->round->publishedTextLeftOut);
    }

    public function testARoundWhoseTrustCheckFailsStartsWithTheConfiguredInstructionAloneAndReadsNoTitle(): void
    {
        $this->trustCheckDown = true;
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame('Review it.', $this->commands->started[0]->start->task);
        self::assertSame(0, $this->titleReads);
    }

    public function testATrustCheckThatFailsBootsNothingAndTheRoundStillStarts(): void
    {
        $this->trustCheckDown = true;
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame([], $this->queries->bootedHeads);
        self::assertCount(1, $this->commands->started);
        self::assertSame([LedgerEventKind::HeadBootSkipped, LedgerEventKind::RoundQueued], $this->ledger->kinds());
        self::assertTrue(array_any($this->logger->logged, static fn (array $line): bool => 'The pull request author counts as untrusted, because the trust check failed.' === $line[0]));
    }

    public function testATrustedAuthorsGreenHeadIsBootedAndRecordsNoSkippedBoot(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertCount(1, $this->queries->bootedHeads);
        self::assertSame([LedgerEventKind::RoundQueued], $this->ledger->kinds());
    }

    public function testAHeadWhoseCiIsNotGreenIsNotBooted(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'), RecordedForge::change('2', self::RED, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame([], $this->queries->bootedHeads);
    }

    public function testAGreenHeadThatFailsToBootWhileMainBootsGoesBackLikeRedCiWithItsReason(): void
    {
        $this->queries->headBoot = BootOutcome::failed('The server did not start.');
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame([], $this->commands->started);
        self::assertSame([LedgerEventKind::HeadRed], $this->ledger->kinds());
        self::assertSame('boot_failed', $this->ledger->payloads()[0]['cause']);
        self::assertSame('The server did not start.', $this->ledger->payloads()[0]['reason']);
        self::assertSame(0, $this->entities->getRepository(PendingHead::class)->count([]));
    }

    public function testAGreenHeadThatFailsToBootLeavesNoFinishedMarkHoldingTheReviewCap(): void
    {
        $this->queueGreenHeadWhileTheForgeIsPaused();
        $this->markFinishedWhileTheLaneLockIsHeld();
        $this->queries->headBoot = BootOutcome::failed('The server did not start.');

        $this->tick();

        self::assertSame([], $this->commands->started);
        self::assertNull($this->queuedInTheReviewLane('7')->ciFinishedAt);
    }

    public function testAHeadMarkedFinishedWhileTheLaneLockWasHeldLosesTheMarkWhenItsNextReadIsRed(): void
    {
        $this->queueGreenHeadWhileTheForgeIsPaused();
        $this->markFinishedWhileTheLaneLockIsHeld();
        $this->checks->recordAgain(str_repeat(self::GREEN, 40), 'green-rerun-red');

        $this->tick();

        self::assertSame([LedgerEventKind::HeadRed], $this->ledger->kinds());
        self::assertNull($this->queuedInTheReviewLane('7')->ciFinishedAt);
    }

    public function testAHeadMarkedFinishedWhoseNextReadIsCancelledStaysDueForTheLanesLook(): void
    {
        $this->queueGreenHeadWhileTheForgeIsPaused();
        $this->markFinishedWhileTheLaneLockIsHeld();
        $this->checks->recordAgain(str_repeat(self::GREEN, 40), 'green-rerun-cancelled');

        $this->tick();

        self::assertSame([LedgerEventKind::HeadRed], $this->ledger->kinds());
        self::assertLessThanOrEqual($this->clock->now(), $this->queuedInTheReviewLane('7')->lookAgainAt);
    }

    public function testAHeadThatFailsToBootIsNotDueForAnotherLaneLookUntilAPush(): void
    {
        $this->queueGreenHeadWhileTheForgeIsPaused();
        $this->markFinishedWhileTheLaneLockIsHeld();
        $this->queries->headBoot = BootOutcome::failed('The server did not start.');

        $this->tick();

        self::assertGreaterThan($this->clock->now()->modify('+30 days'), $this->queuedInTheReviewLane('7')->lookAgainAt);
    }

    public function testAHeadThatFailsToBootBeforeAnyRoundIsHandedBackWithItsReasonAndParked(): void
    {
        $this->queueGreenHeadWhileTheForgeIsPaused();
        $this->queries->headBoot = BootOutcome::failed('The server did not start.');

        $this->tick();

        $queued = $this->queuedInTheReviewLane('7');
        self::assertSame([str_repeat(self::GREEN, 40), 'The server did not start.'], [$queued->head, $queued->bootFailure]);
        self::assertGreaterThan($this->clock->now()->modify('+364 days'), $queued->lookAgainAt);
        self::assertSame(0, $this->entities->getRepository(PendingHead::class)->count([]));
    }

    public function testAReviewedHeadThatFailsToBootIsWithdrawnAndHandedBackWithItsReasonAndParked(): void
    {
        $this->relistAReviewedHeadThatFailsToBoot();

        $this->tick();

        $queued = $this->queuedInTheReviewLane('7');
        self::assertSame(['round-1'], $this->commands->markedStale);
        self::assertSame([str_repeat(self::GREEN, 40), 'The server did not start.'], [$queued->head, $queued->bootFailure]);
        self::assertGreaterThan($this->clock->now()->modify('+364 days'), $queued->lookAgainAt);
        self::assertSame(0, $this->entities->getRepository(PendingHead::class)->count([]));
    }

    public function testAReviewedHeadWhoseWithdrawalReviewRefusesIsStillHandedBackAndItsWithdrawalStaysOwed(): void
    {
        $this->relistAReviewedHeadThatFailsToBoot();
        $this->commands->markFailure = new RuntimeException('the review database is down');

        $this->tick();

        self::assertSame('The server did not start.', $this->queuedInTheReviewLane('7')->bootFailure);
        self::assertSame(1, $this->entities->getRepository(PendingHead::class)->count([]));
        $this->commands->markFailure = null;
        $this->clock->modify('+61 seconds');
        $this->tick();
        self::assertSame(['round-1', 'round-1'], $this->commands->markedStale);
        self::assertSame([[str_repeat(self::GREEN, 40), 'The server did not start.']], $this->handedBackAfterFailedBoot());
    }

    public function testAHandBackTheLaneRefusesLeavesTheReviewedHeadPendingWithItsWithdrawalTaken(): void
    {
        $this->relistAReviewedHeadThatFailsToBoot();
        $this->rejectReviewLaneWrites();

        $this->tick();

        self::assertSame(['round-1'], $this->commands->markedStale);
        self::assertSame([1, null], [$this->entities->getRepository(PendingHead::class)->count([]), $this->queuedInTheReviewLane('7')->bootFailure]);
        $this->entities->getConnection()->executeStatement('DROP TRIGGER reject_queue');
        $this->clock->modify('+1 hour');
        $this->tick();
        self::assertSame(['round-1'], $this->commands->markedStale);
        self::assertSame('The server did not start.', $this->queuedInTheReviewLane('7')->bootFailure);
    }

    // No lane row, because the round start took it and a head relisted at the same commit is not queued again (issue #5419).
    public function testAReviewedHeadWithoutALaneEntryThatFailsToBootIsWithdrawnAndHandedBackOnce(): void
    {
        $this->relistAReviewedHeadWithoutALaneEntryThatFailsToBoot();
        self::assertNull($this->reviewLaneHeads()->queued('alpha', new ChangeId('7')));

        $this->tick();
        $this->clock->modify('+1 hour');
        $this->tick();

        self::assertSame(['round-1'], $this->commands->markedStale);
        self::assertSame([[str_repeat(self::GREEN, 40), 'The server did not start.']], $this->handedBackAfterFailedBoot());
        self::assertSame([2, 1], [count($this->queries->bootedHeads), count($this->commands->started)], 'The head booted once for its round and once relisted, with no retry.');
    }

    public function testAHandBackTheLaneCannotInsertLeavesTheReviewedHeadPendingAndTheNextTickHandsItBack(): void
    {
        $this->relistAReviewedHeadWithoutALaneEntryThatFailsToBoot();
        $this->rejectReviewLaneWrites('INSERT');

        $this->tick();

        self::assertSame([1, []], [$this->entities->getRepository(PendingHead::class)->count([]), $this->handedBackAfterFailedBoot()]);
        $this->entities->getConnection()->executeStatement('DROP TRIGGER reject_queue');
        $this->clock->modify('+1 hour');
        $this->tick();
        self::assertSame([[str_repeat(self::GREEN, 40), 'The server did not start.']], $this->handedBackAfterFailedBoot());
    }

    public function testAPullRequestClosedWhileItsReviewedHeadBootsGetsNoHandBack(): void
    {
        $this->relistAReviewedHeadWithoutALaneEntryThatFailsToBoot();
        $this->queries->whileBooting = function (): void {
            $this->queries->whileBooting = null;
            $this->listing->opens('alpha');
            $this->tick();
        };

        $this->tick();

        self::assertCount(2, $this->queries->bootedHeads);
        self::assertNull($this->reviewLaneHeads()->queued('alpha', new ChangeId('7')));
    }

    public function testAReviewedHeadWhoseCiTurnsRedIsWithdrawnWithoutABootHandBack(): void
    {
        $this->startRoundOnGreenHead();
        $this->pushedHeads()->queue('alpha', new ChangeId('7'), new CommitId(str_repeat(self::GREEN, 40)));
        $this->checks->recordAgain(str_repeat(self::GREEN, 40), 'green-rerun-red');
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T10:05:00Z'));

        $this->tick();

        self::assertSame(['round-1'], $this->commands->markedStale);
        self::assertSame([WithdrawalCause::FailedCheck], $this->commands->staleCauses);
        self::assertNull($this->queuedInTheReviewLane('7')->bootFailure);
        self::assertSame([], $this->handedBackAfterFailedBoot());
    }

    public function testAReviewedHeadWhoseTextWasRewrittenIsWithdrawnWithoutABootHandBack(): void
    {
        $this->startRoundOnGreenHead();
        $this->pushedHeads()->queue('alpha', new ChangeId('7'), new CommitId(str_repeat(self::GREEN, 40)));
        $this->rewriteTheText();

        $this->tick();

        self::assertSame([WithdrawalCause::TextRewritten], $this->commands->staleCauses);
        self::assertSame([], $this->handedBackAfterFailedBoot());
    }

    public function testAHandBackTheLaneRefusesLeavesTheHeadPendingAndTheNextTickHandsItBack(): void
    {
        $this->queueGreenHeadWhileTheForgeIsPaused();
        $this->queries->headBoot = BootOutcome::failed('The server did not start.');
        $this->rejectReviewLaneWrites();

        $this->tick();

        self::assertSame([1, null], [$this->entities->getRepository(PendingHead::class)->count([]), $this->queuedInTheReviewLane('7')->bootFailure]);
        $this->entities->getConnection()->executeStatement('DROP TRIGGER reject_queue');
        $this->clock->modify('+1 hour');
        $this->tick();
        self::assertSame('The server did not start.', $this->queuedInTheReviewLane('7')->bootFailure);
    }

    public function testAHeadThatFailsToBootBeforeAnyLaneLookIsNotMarkedFinishedByALaterLaneTurn(): void
    {
        $this->queueGreenHeadWhileTheForgeIsPaused();
        $this->queries->headBoot = BootOutcome::failed('The server did not start.');

        $this->tick();
        $this->clock->modify('+2 hours');

        self::assertSame([], $this->admitToTheReviewLane());
        self::assertNull($this->queuedInTheReviewLane('7')->ciFinishedAt, 'A lane turn marked a head the watcher sent back before any look.');
    }

    public function testAHandBackAfterALookStartedKeepsThatLookFromMarkingTheHeadFinished(): void
    {
        $this->queueGreenHeadWhileTheForgeIsPaused();
        $queued = $this->queuedInTheReviewLane('7');
        $look = $this->reviewLaneHeads()->startLook($queued);
        self::assertIsInt($look);

        $this->pushedHeads()->handBackFailedBoot('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'), 'The server did not start.');
        $this->reviewLaneHeads()->recordFinished($queued, $this->clock->now(), $look);

        self::assertNull($this->queuedInTheReviewLane('7')->ciFinishedAt);
    }

    public function testAHandBackOfAnotherCommitLeavesTheFinishedMarkOfTheQueuedHeadAlone(): void
    {
        $this->queueGreenHeadWhileTheForgeIsPaused();
        $this->markFinishedWhileTheLaneLockIsHeld();
        $queued = $this->queuedInTheReviewLane('7');

        $this->pushedHeads()->handBackFailedBoot('alpha', RecordedForge::change('7', self::RED, '2026-11-02T09:00:00Z'), 'The server did not start.');

        self::assertEquals($queued->ciFinishedAt, $this->queuedInTheReviewLane('7')->ciFinishedAt);
    }

    public function testAHeadThatFailsToBootIsNotReadAgainUntilItsPullRequestChanges(): void
    {
        $this->queries->headBoot = BootOutcome::failed('The server did not start.');
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->tick();
        $this->clock->modify('+1 hour');

        $this->tick();

        self::assertCount(1, $this->queries->bootedHeads);
        self::assertCount(1, $this->checks->asked);
    }

    public function testAFailedBootWithdrawsTheApprovalsOfTheRoundAlreadyStartedOnThatHead(): void
    {
        $this->startRoundOnGreenHead();
        $this->queries->headBoot = BootOutcome::failed('The server did not start.');
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T10:05:00Z'));

        $this->tick();

        self::assertSame(['round-1'], $this->commands->markedStale);
        self::assertSame([LedgerEventKind::RoundQueued, LedgerEventKind::HeadRed, LedgerEventKind::VerdictsStale], $this->ledger->kinds());
        self::assertTrue($this->storedStale(self::GREEN));
    }

    public function testARewrittenPullRequestTextWithdrawsTheApprovalOfTheRoundOnTheUnchangedHead(): void
    {
        $this->startRoundOnGreenHead();
        $this->rewriteTheText();

        $this->tick();

        self::assertSame(['round-1'], $this->commands->markedStale);
        self::assertSame([WithdrawalCause::TextRewritten], $this->commands->staleCauses);
        self::assertSame([LedgerEventKind::RoundQueued, LedgerEventKind::VerdictsStale], $this->ledger->kinds());
        self::assertTrue($this->storedStale(self::GREEN));
    }

    public function testAnEditThatLeavesThePullRequestTextAsReviewedKeepsTheApproval(): void
    {
        $this->startRoundOnGreenHead();
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T10:05:00Z'));

        $this->tick();

        self::assertSame([], $this->commands->markedStale);
        self::assertFalse($this->storedStale(self::GREEN));
        self::assertCount(1, $this->commands->started);
    }

    public function testAHeadWhoseTextWasRewrittenIsReviewedAgainOnItsNextTick(): void
    {
        $this->startRoundOnGreenHead();
        $this->rewriteTheText();
        $this->tick();
        $this->clock->modify('+61 seconds');

        $this->tick();

        self::assertCount(2, $this->commands->started);
        self::assertSame("feat: add the thing\n\nThe body, rewritten by the rework.\n\nReview it.", $this->commands->started[1]->start->task);
        self::assertFalse($this->storedStale(self::GREEN));
    }

    public function testARewrittenTextIsWithdrawnOnlyOnce(): void
    {
        $this->startRoundOnGreenHead();
        $this->rewriteTheText();
        $this->tick();
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T10:10:00Z'));
        $this->clock->modify('+61 seconds');

        $this->tick();

        self::assertSame(['round-1'], $this->commands->markedStale);
    }

    public function testAWithdrawalReviewCannotTakeLeavesTheHeadDueAndIsSentAgainOnItsNextTry(): void
    {
        $this->startRoundOnGreenHead();
        $this->queries->headBoot = BootOutcome::failed('The server did not start.');
        $this->commands->markFailure = new RuntimeException('the review database is down');
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T10:05:00Z'));
        $this->tick();
        $this->commands->markFailure = null;

        $this->clock->modify('+61 seconds');
        $this->tick();

        self::assertSame(['round-1', 'round-1'], $this->commands->markedStale);
        self::assertSame([LedgerEventKind::RoundQueued, LedgerEventKind::HeadRed, LedgerEventKind::VerdictsStale, LedgerEventKind::HeadFailed, LedgerEventKind::HeadRed], $this->ledger->kinds());
        self::assertSame(0, $this->entities->getRepository(PendingHead::class)->count([]));
    }

    public function testAWithdrawalReviewRefusesIsTheHeadFailedCauseWithReviewsReason(): void
    {
        $this->failToWithdrawOnARefusedHead();

        self::assertSame(VerdictsWithdrawalRefused::class.": Review refused to withdraw the verdicts of the head's round: RuntimeException: the review database is down", $this->causeOf(LedgerEventKind::HeadFailed));
    }

    public function testAWithdrawalRefusedThroughTheCommandBusNamesTheHandlersOwnException(): void
    {
        $this->startRoundOnGreenHead();
        $this->queries->headBoot = BootOutcome::failed('The server did not start.');
        $this->commands->markFailure = new HandlerFailedException(new Envelope(new MarkVerdictsStale('round-1')), [new LogicException('No round round-1 is known.')]);
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T10:05:00Z'));

        $this->tick();

        self::assertStringEndsWith(": Review refused to withdraw the verdicts of the head's round: LogicException: No round round-1 is known.", $this->causeOf(LedgerEventKind::HeadFailed));
    }

    public function testAHeadWhoseWithdrawalIsRefusedFourTimesIsHandedOverWithTheRefusalAsItsCause(): void
    {
        $this->startRoundOnGreenHead();
        $this->queries->headBoot = BootOutcome::failed('The server did not start.');
        $this->commands->markFailure = new RuntimeException('the review database is down');
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T10:05:00Z'));

        $this->tickEvery('+20 minutes', 4);

        self::assertStringStartsWith(VerdictsWithdrawalRefused::class.': ', $this->causeOf(LedgerEventKind::HeadHandedOver));
    }

    public function testAWithdrawalReviewCannotTakeIsSentAgainWhenTheHeadBootsOnItsNextTry(): void
    {
        $this->failToWithdrawOnARefusedHead();
        $this->queries->headBoot = BootOutcome::booted();

        $this->clock->modify('+61 seconds');
        $this->tick();

        self::assertSame(['round-1', 'round-1'], $this->commands->markedStale);
        self::assertCount(2, $this->commands->started);
    }

    public function testAWithdrawalReviewCannotTakeIsSentAgainWhenTheHeadsBootCrashesOnItsNextTry(): void
    {
        $this->failToWithdrawOnARefusedHead();
        $this->queries->headBoot = BootOutcome::crashed('composer could not run');

        $this->clock->modify('+61 seconds');
        $this->tick();

        self::assertSame(['round-1', 'round-1'], $this->commands->markedStale);
    }

    public function testAWithdrawalReviewCannotTakeIsSentAgainWhenTheHeadHasMovedOnItsNextTry(): void
    {
        $this->failToWithdrawOnARefusedHead();
        $this->queries->headBoot = BootOutcome::booted();
        $this->queries->move = new HeadMove(HeadMoveKind::Commits, new Paths('src/Feature.php'));
        $this->listing->opens('alpha', RecordedForge::change('7', self::NEXT_GREEN, '2026-11-02T10:10:00Z'));

        $this->clock->modify('+61 seconds');
        $this->tick();

        self::assertSame(['round-1', 'round-1'], $this->commands->markedStale);
    }

    public function testAHeadThatBootsAgainStartsNoFreshRoundWhileItsWithdrawalIsStillRefused(): void
    {
        $this->failToWithdrawOnARefusedHead();
        $this->queries->headBoot = BootOutcome::booted();
        $this->commands->markFailure = new RuntimeException('the review database is still down');

        $this->clock->modify('+61 seconds');
        $this->tick();

        self::assertCount(1, $this->commands->started);
        self::assertTrue($this->storedStale(self::GREEN));
    }

    public function testATakenWithdrawalIsNotSentAgain(): void
    {
        $this->startRoundOnGreenHead();
        $this->queries->headBoot = BootOutcome::failed('The server did not start.');
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T10:05:00Z'));
        $this->tick();
        $this->queries->headBoot = BootOutcome::booted();
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T10:10:00Z'));

        $this->tick();

        self::assertSame(['round-1'], $this->commands->markedStale);
    }

    public function testAMovedHeadThatFailsToBootLeavesTheEarlierHeadsRoundToTheStaleCheckWithoutWithdrawingIt(): void
    {
        $this->startRoundOnGreenHead();
        $this->queries->headBoot = BootOutcome::failed('The server did not start.');
        $this->queries->move = new HeadMove(HeadMoveKind::Commits, new Paths('src/Feature.php'));
        $this->listing->opens('alpha', RecordedForge::change('7', self::NEXT_GREEN, '2026-11-02T10:05:00Z'));

        $this->tick();

        self::assertSame([], $this->commands->markedStale);
        self::assertSame([LedgerEventKind::RoundQueued, LedgerEventKind::HeadRed, LedgerEventKind::VerdictsStale], $this->ledger->kinds());
        self::assertCount(1, $this->commands->started);
    }

    public function testAHeadWhoseApprovalsWereWithdrawnStartsAFreshRoundOnceItBootsAgain(): void
    {
        $this->startRoundOnGreenHead();
        $this->queries->headBoot = BootOutcome::failed('The server did not start.');
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T10:05:00Z'));
        $this->tick();
        $this->queries->headBoot = BootOutcome::booted();
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T10:10:00Z'));

        $this->tick();

        self::assertCount(2, $this->commands->started);
        self::assertFalse($this->storedStale(self::GREEN));
    }

    public function testAStaleRoundsHeadQueuedAgainLeavesANewerHeadAListingQueuedMeanwhile(): void
    {
        $this->startRoundOnGreenHead();
        $this->queries->headBoot = BootOutcome::failed('The server did not start.');
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T10:05:00Z'));
        $this->tick();
        $this->queries->headBoot = BootOutcome::booted();
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T10:10:00Z'));
        $this->requeueRightAfterAListingQueued(self::NEXT_GREEN);

        $this->tick();

        self::assertSame(str_repeat(self::NEXT_GREEN, 40), $this->queuedInTheReviewLane('7')->head);
        self::assertCount(1, $this->commands->started);
    }

    public function testAFinishedHeadWaitsWhileTheLaneLockIsHeldAndStartsOnceALaterTickAdmitsIt(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));

        $this->tickWhileTheLaneLockIsHeld();
        $startedWhileHeld = count($this->commands->started);
        $this->tick();

        self::assertSame(0, $startedWhileHeld);
        self::assertCount(1, $this->commands->started);
        self::assertSame([LedgerEventKind::RoundQueued], $this->ledger->kinds());
        self::assertNull($this->reviewLaneHeads()->queued('alpha', new ChangeId('7')), 'The round took its admitted entry.');
    }

    public function testWithEveryReviewSlotHeldAHeadWithFinishedCiIsNotAdmittedAndStaysQueued(): void
    {
        $this->fillTheOnlyReviewSlotAndQueueAnotherGreenHead();

        self::assertSame([1, str_repeat(self::GREEN, 40), 1, false], [count($this->commands->started), $this->queuedInTheReviewLane('8')->head, $this->entities->getRepository(PendingHead::class)->count([]), $this->hasStartedRound('8')]);
    }

    public function testAFreshGreenHeadWaitingTenTicksForASlotIsBootedOnceAtItsAdmissionAndQueuedOnce(): void
    {
        $this->fillTheOnlyReviewSlotAndQueueAnotherGreenHead();
        $this->tickEvery('+61 seconds', 10);
        self::assertCount(1, $this->queries->bootedHeads, 'Only the slot holder was booted while the head waited.');
        $this->entities->getConnection()->transactional(fn () => $this->reviewSlots()->ended('round-1'));
        $this->clock->modify('+61 seconds');

        $this->tick();

        self::assertSame([2, 2], [count($this->queries->bootedHeads), count($this->commands->started)]);
        self::assertSame(str_repeat(self::GREEN, 40), $this->queries->bootedHeads[1]->head->commit->hash);
    }

    public function testARetriedHeadThatConflictsWithMainIsNotBootedAndKeepsItsRetryUntilTheLaneAdmitsIt(): void
    {
        $this->retryTheEndedRoundOfAHeadThatConflictsWithMain();

        $this->tickEvery('+61 seconds', 5);

        self::assertCount(1, $this->queries->bootedHeads, 'Only the round that ended was booted for.');
        self::assertCount(1, $this->commands->started);
        self::assertNull($this->reviewLaneHeads()->queued('alpha', new ChangeId('7')), 'The conflict took the head off the lane.');
        self::assertSame([true, 1], [$this->roundOfTheGreenHead()->retryWasRequested(), $this->entities->getRepository(PendingHead::class)->count([])]);
    }

    public function testARetriedHeadBootsOnceAndStartsOneRoundOnceTheLaneAdmitsIt(): void
    {
        $this->retryTheEndedRoundOfAHeadThatConflictsWithMain();
        $this->tickEvery('+61 seconds', 5);
        $this->conflictsWithMain = false;

        $this->tickEvery('+61 seconds', 3);

        self::assertSame([2, 2], [count($this->queries->bootedHeads), count($this->commands->started)]);
        self::assertSame(['round-2', false], [$this->roundOfTheGreenHead()->roundId(), $this->roundOfTheGreenHead()->retryWasRequested()]);
    }

    // Asked between the look at the round and its start, because the start would otherwise replace a round whose writes were kept as Intakt's own.
    public function testARetryAskedWhileItsHeadIsBeingSettledStartsARoundOnlyOnTheNextTick(): void
    {
        $this->startRoundOnGreenHead();
        $this->entities->getConnection()->transactional(fn () => $this->reviewSlots()->ended('round-1'));
        $this->pushedHeads()->queue('alpha', new ChangeId('7'), new CommitId(str_repeat(self::GREEN, 40)));
        new PendingHeads($this->entities, $this->clock)->enqueue('alpha', [RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z')]);
        $this->network->whenAsked = function (): void {
            $this->network->whenAsked = null;
            $this->startedRounds()->requestRetry($this->roundOfTheGreenHead());
        };

        $this->tick();
        self::assertNotInstanceOf(Closure::class, $this->network->whenAsked);
        self::assertSame([1, true, 1], [count($this->commands->started), $this->roundOfTheGreenHead()->retryWasRequested(), $this->entities->getRepository(PendingHead::class)->count([])]);

        $this->clock->modify('+61 seconds');
        $this->tick();
        self::assertSame([2, 'round-2'], [count($this->commands->started), $this->roundOfTheGreenHead()->roundId()]);
    }

    public function testAHeadThatOwesAWithdrawalBootsWithoutAnAdmission(): void
    {
        $this->failToWithdrawOnARefusedHead();
        $this->queries->headBoot = BootOutcome::booted();
        $bootedBefore = count($this->queries->bootedHeads);
        $this->clock->modify('+61 seconds');

        $this->tickWhileTheLaneLockIsHeld();

        self::assertSame(['round-1', 'round-1'], $this->commands->markedStale);
        self::assertCount($bootedBefore + 1, $this->queries->bootedHeads);
        self::assertCount(1, $this->commands->started, 'The lane admitted nothing.');
    }

    public function testATickThatAdmitsAnotherChangeLeavesAFreshGreenHeadUnbootedAndDue(): void
    {
        $this->reviewSlots = 1;
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'), RecordedForge::change('8', self::GREEN, '2026-11-02T09:05:00Z'));

        $this->tick();

        self::assertCount(1, $this->commands->started);
        self::assertCount(1, $this->queries->bootedHeads, 'Only the admitted head was booted.');
        self::assertSame([true, false], [$this->hasStartedRound('7'), $this->hasStartedRound('8')]);
    }

    public function testAPendingHeadTheLaneAdmitsByAgeIsBootedOnceBeforeItsRoundStarts(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('8', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->tick();
        $this->clock->modify('+31 minutes');

        $this->tick();

        self::assertCount(1, $this->queries->bootedHeads);
        self::assertCount(1, $this->commands->started);
    }

    public function testAFreshGreenHeadWhoseBootFailsAtItsAdmissionStartsNoRound(): void
    {
        $this->fillTheOnlyReviewSlotAndQueueAnotherGreenHead();
        $this->entities->getConnection()->transactional(fn () => $this->reviewSlots()->ended('round-1'));
        $this->queries->headBoot = BootOutcome::failed('The server did not start.');
        $this->clock->modify('+61 seconds');

        $this->tick();

        self::assertCount(1, $this->commands->started);
        self::assertFalse($this->hasStartedRound('8'));
        self::assertContains(LedgerEventKind::HeadRed, $this->ledger->kinds());
    }

    public function testAfterTheRoundInTheOnlyReviewSlotRecordsItsVerdictTheNextTickAdmitsTheQueuedHead(): void
    {
        $this->fillTheOnlyReviewSlotAndQueueAnotherGreenHead();
        $this->entities->getConnection()->transactional(fn () => $this->reviewSlots()->ended('round-1'));
        $this->clock->modify('+61 seconds');

        $this->tick();

        self::assertSame([2, true, null], [count($this->commands->started), $this->hasStartedRound('8'), $this->reviewLaneHeads()->queued('alpha', new ChangeId('8'))]);
    }

    public function testAfterTheRoundInTheOnlyReviewSlotStallsAtItsWaitCeilingTheNextTickAdmitsTheQueuedHead(): void
    {
        $this->fillTheOnlyReviewSlotAndQueueAnotherGreenHead();
        $this->stalledRounds->stall('round-1');
        $this->clock->modify('+61 seconds');

        $this->tick();

        self::assertSame([2, true, null], [count($this->commands->started), $this->hasStartedRound('8'), $this->reviewLaneHeads()->queued('alpha', new ChangeId('8'))]);
    }

    public function testAVerdictWhoseTransactionRollsBackKeepsTheOnlyReviewSlotHeld(): void
    {
        $this->fillTheOnlyReviewSlotAndQueueAnotherGreenHead();
        $connection = $this->entities->getConnection();
        $connection->beginTransaction();
        $this->reviewSlots()->ended('round-1');
        $connection->rollBack();
        $this->clock->modify('+61 seconds');

        $this->tick();

        self::assertSame([1, false], [count($this->commands->started), $this->hasStartedRound('8')]);
        self::assertSame(str_repeat(self::GREEN, 40), $this->queuedInTheReviewLane('8')->head);
    }

    public function testAfterTheRoundInTheOnlyReviewSlotIsAbandonedByItsClosedPullRequestTheNextTickAdmitsTheQueuedHead(): void
    {
        $this->fillTheOnlyReviewSlotAndQueueAnotherGreenHead();
        $this->listing->opens('alpha', RecordedForge::change('8', self::GREEN, '2026-11-02T09:05:00Z'));
        $this->clock->modify('+61 seconds');

        $this->tick();

        self::assertSame([2, true], [count($this->commands->started), $this->hasStartedRound('8')]);
    }

    public function testAfterAPushReplacesTheHeadOfTheRoundInTheOnlyReviewSlotTheNextTickAdmitsTheQueuedHead(): void
    {
        $this->fillTheOnlyReviewSlotAndQueueAnotherGreenHead();
        $this->queries->move = new HeadMove(HeadMoveKind::Commits, new Paths('src/Feature.php'));
        $this->listing->opens('alpha', RecordedForge::change('7', self::PENDING, '2026-11-02T09:10:00Z'), RecordedForge::change('8', self::GREEN, '2026-11-02T09:05:00Z'));
        $this->clock->modify('+61 seconds');
        $this->tick();
        $startedWhileTheRoundRan = count($this->commands->started);
        $this->clock->modify('+61 seconds');

        $this->tick();

        self::assertSame([1, 2, true], [$startedWhileTheRoundRan, count($this->commands->started), $this->hasStartedRound('8')]);
    }

    // Another project's round commits after this tick counted the last slot free and before its start, as an overlapping tick's would.
    public function testATickAdmittedIntoTheLastFreeSlotThatAnotherProjectsRoundTookStartsNoRoundAndKeepsTheHeadQueued(): void
    {
        $this->reviewSlots = 1;
        $this->admission = $this->admittingThen(function (): void {
            $other = new StartedRound('beta', RecordedForge::change('3', self::GREEN, '2026-11-02T09:00:00Z'), 'round-beta');
            $this->entities->persist($other);
            $this->entities->flush();
            $this->entities->detach($other);
        });
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('8', self::GREEN, '2026-11-02T09:05:00Z'));

        $this->tick();

        self::assertSame([[], false, str_repeat(self::GREEN, 40)], [$this->commands->started, $this->hasStartedRound('8'), $this->queuedInTheReviewLane('8')->head]);
    }

    public function testATickWhileAnotherStartCountsTheReviewSlotsStartsNoRoundAndALaterTickStartsIt(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('8', self::GREEN, '2026-11-02T09:05:00Z'));
        $other = self::getContainer()->get(LockFactory::class)->createLock(ReviewSlots::START_LOCK);
        self::assertTrue($other->acquire(false));
        try {
            $this->tick();
        } finally {
            $other->release();
        }
        $startedWhileCounted = count($this->commands->started);
        $this->clock->modify('+61 seconds');

        $this->tick();

        self::assertSame([0, 1], [$startedWhileCounted, count($this->commands->started)]);
    }

    public function testAFinishedHeadWithoutACurrentAdmissionStartsNoRoundAndStaysDue(): void
    {
        $this->admission = self::createStub(ReviewLaneAdmission::class);
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame([], $this->commands->started);
        self::assertSame([], $this->ledger->kinds());
        self::assertSame(1, $this->entities->getRepository(PendingHead::class)->count([]));
        self::assertSame(str_repeat(self::GREEN, 40), $this->queuedInTheReviewLane('7')->head);
    }

    public function testAnAdmissionOfAnotherHeadOfTheChangeStartsNoRound(): void
    {
        $admission = self::createStub(ReviewLaneAdmission::class);
        $other = self::createStub(AdmittedReviewHead::class);
        $other->method('project')->willReturn('alpha');
        $other->method('change')->willReturn(new ChangeId('7'));
        $other->method('commit')->willReturn(new CommitId(str_repeat(self::NEXT_GREEN, 40)));
        $other->method('admittedBy')->willReturn(AdmittedBy::FinishedCi);
        $admission->method('admit')->willReturn([$other]);
        $this->admission = $admission;
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame([], $this->commands->started);
    }

    public function testAnAdmissionAPushReplacedBeforeTheTakeCommitsNoRoundAndKeepsTheNewerHead(): void
    {
        $this->admission = $this->admittingThen(fn () => $this->pushedHeads()->queue('alpha', new ChangeId('7'), new CommitId(str_repeat(self::NEXT_GREEN, 40))));
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertCount(1, $this->commands->started, 'The admission let the round start.');
        self::assertSame(['round-1'], array_column($this->commands->discarded, 'roundId'));
        self::assertSame([], $this->ledger->kinds(), 'No queued line for the round that could not commit.');
        self::assertSame(0, $this->entities->getRepository(StartedRound::class)->count([]));
        self::assertSame(str_repeat(self::NEXT_GREEN, 40), $this->queuedInTheReviewLane('7')->head);
        self::assertSame(1, $this->entities->getRepository(PendingHead::class)->count([]), 'The head stays due.');
    }

    public function testAHeadWithFinishedCiStartsItsRoundBeforeAPendingHeadTheLaneAdmitsByAgeInTheSameProject(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('8', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->tick();
        $this->clock->modify('+31 minutes');
        $this->listing->opens('alpha', RecordedForge::change('8', self::PENDING, '2026-11-02T09:00:00Z'), RecordedForge::change('7', self::GREEN, '2026-11-02T10:30:00Z'));

        $this->tick();

        self::assertSame([str_repeat(self::GREEN, 40), str_repeat(self::PENDING, 40)], array_map(static fn (StartReviewAtHead $start): string => $start->head->hash, $this->commands->started));
        self::assertSame(2, $this->entities->getRepository(StartedRound::class)->count([]));
    }

    public function testAPushedHeadPendingForThirtyMinutesStartsItsRoundAndItsCiIsStillReadAfterwards(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('8', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->tick();
        $this->clock->modify('+29 minutes');
        $this->tick();
        $startedBeforeThirtyMinutes = count($this->commands->started);

        $this->clock->modify('+1 minute');
        $this->tick();

        self::assertSame(0, $startedBeforeThirtyMinutes);
        self::assertSame([str_repeat(self::PENDING, 40)], array_map(static fn (StartReviewAtHead $start): string => $start->head->hash, $this->commands->started));
        self::assertSame(1, $this->entities->getRepository(StartedRound::class)->count([]));
        self::assertStringStartsWith('2026-11-02 10:31:00', $this->readAgainAtOf('8'), 'The started head is still read again like a pending one.');
        self::assertNull($this->reviewLaneHeads()->queued('alpha', new ChangeId('8')), 'The round took its admitted entry.');
    }

    public function testAPushedHeadStartedAfterThirtyMinutesPendingIsNoLongerReadOnceItsCiTurnsGreenAndKeepsItsOneCurrentRound(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('8', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->tick();
        $this->clock->modify('+30 minutes');
        $this->tick();
        self::assertStringStartsWith('2026-11-02 10:31:00', $this->readAgainAtOf('8'), 'The age start kept the head read again.');
        $this->checks->recordAgain(str_repeat(self::PENDING, 40), 'pending-rerun-green');
        $this->clock->modify('+61 seconds');

        $this->tick();

        self::assertCount(1, $this->commands->started, 'Green CI starts no second round.');
        self::assertSame(1, $this->entities->getRepository(StartedRound::class)->count([]));
        self::assertSame(0, $this->entities->getRepository(PendingHead::class)->count([]), 'Green CI ended the wait.');
        self::assertSame([], $this->commands->markedStale);
        self::assertFalse($this->storedStale(self::PENDING));
    }

    public function testAHeadStartedByAgeWhoseCiTurnsGreenIsNoLongerReadAndKeepsItsOneCurrentRound(): void
    {
        $this->checks->recordAgain(str_repeat(self::GREEN, 40), 'green-rerun-pending');
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->tick();
        $this->clock->modify('+31 minutes');
        $this->rerunBetweenTheWatcherAndTheLane('green-rerun-pending', 'green-rerun-pending');
        $this->tick();
        self::assertStringStartsWith('2026-11-02 10:32:00', $this->readAgainAtOf('7'), 'The age start kept the head read again.');
        $this->watcherChecks = null;
        $this->handler = $this->handler();
        $this->checks->recordAgain(str_repeat(self::GREEN, 40), 'green');
        $this->clock->modify('+61 seconds');

        $this->tick();

        self::assertCount(1, $this->commands->started, 'Green CI starts no second round.');
        self::assertSame(1, $this->entities->getRepository(StartedRound::class)->count([]));
        self::assertSame(0, $this->entities->getRepository(PendingHead::class)->count([]), 'Green CI ended the wait.');
        self::assertSame([], $this->commands->markedStale);
        self::assertFalse($this->storedStale(self::GREEN));
    }

    public function testAHeadWithFinishedCiStartsBeforeAHeadTheLaneAdmitsByAgeAfterTheWatcherReadBothGreen(): void
    {
        $this->checks->recordAgain(str_repeat(self::GREEN, 40), 'green-rerun-pending');
        $older = RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z');
        $this->listing->opens('alpha', $older);
        $this->tick();
        $this->clock->modify('+31 minutes');
        $this->rerunBetweenTheWatcherAndTheLane('green', 'green-rerun-pending', str_repeat(self::GREEN, 40));
        $this->listing->opens('alpha', $older, RecordedForge::change('9', self::NEXT_GREEN, '2026-11-02T10:30:00Z'));

        $this->tick();

        self::assertSame([str_repeat(self::NEXT_GREEN, 40), str_repeat(self::GREEN, 40)], array_map(static fn (StartReviewAtHead $start): string => $start->head->hash, $this->commands->started));
    }

    public function testAMarkedBlockerStartsItsRoundBeforeAHeadWhoseCiFinishedFirst(): void
    {
        $heads = $this->reviewLaneHeads();
        $queue = new QueuePushedHead($heads, $this->clock, $this->logger, new NothingLands());
        $queue->queue('alpha', new ChangeId('7'), new CommitId(str_repeat(self::GREEN, 40)));
        $queue->queue('alpha', new ChangeId('9'), new CommitId(str_repeat(self::NEXT_GREEN, 40)));
        $earlier = $this->queuedInTheReviewLane('7');
        $heads->recordFinished($earlier, $this->clock->now(), (int) $heads->startLook($earlier));
        $heads->recordBlocker($this->queuedInTheReviewLane('9'));
        $this->clock->modify('+1 minute');
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'), RecordedForge::change('9', self::NEXT_GREEN, '2026-11-02T10:30:00Z'));

        $this->tick();

        self::assertSame([str_repeat(self::NEXT_GREEN, 40), str_repeat(self::GREEN, 40)], array_map(static fn (StartReviewAtHead $start): string => $start->head->hash, $this->commands->started));
    }

    public function testAHeadTheLaneAdmitsByAgeAfterTheWatcherReadItGreenKeepsItsCiReadAndLosesItsApprovalsWhenItTurnsRed(): void
    {
        $this->checks->recordAgain(str_repeat(self::GREEN, 40), 'green-rerun-pending');
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->tick();
        $this->clock->modify('+31 minutes');
        $this->rerunBetweenTheWatcherAndTheLane('green', 'green-rerun-pending');

        $this->tick();

        self::assertCount(1, $this->commands->started);
        self::assertSame(1, $this->entities->getRepository(StartedRound::class)->count([]));
        self::assertStringStartsWith('2026-11-02 10:32:00', $this->readAgainAtOf('7'), 'The age admission kept the head read again.');

        $this->watcherChecks = null;
        $this->handler = $this->handler();
        $this->checks->recordAgain(str_repeat(self::GREEN, 40), 'green-rerun-red');
        $this->clock->modify('+61 seconds');
        $this->tick();

        self::assertSame(['round-1'], $this->commands->markedStale);
        self::assertTrue($this->storedStale(self::GREEN));
        self::assertSame([LedgerEventKind::HeadPending, LedgerEventKind::RoundQueued, LedgerEventKind::HeadRed, LedgerEventKind::VerdictsStale], $this->ledger->kinds());
    }

    public function testACancelledRerunOfAHeadWithARoundLeavesItsStatusToTheWithdrawal(): void
    {
        $this->checks->recordAgain(str_repeat(self::GREEN, 40), 'green-rerun-pending');
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->tick();
        $this->clock->modify('+31 minutes');
        $this->rerunBetweenTheWatcherAndTheLane('green', 'green-rerun-pending');
        $this->tick();
        $this->watcherChecks = null;
        $this->handler = $this->handler();
        $this->checks->recordAgain(str_repeat(self::GREEN, 40), 'green-rerun-cancelled');
        $this->clock->modify('+61 seconds');

        $this->tick();

        self::assertSame(['round-1'], $this->commands->markedStale);
        self::assertSame([WithdrawalCause::CiCancelled], $this->commands->staleCauses);
        self::assertSame([], $this->publishedStatuses());
    }

    public function testAHeadTheLaneAdmitsByAgeAfterTheWatcherReadItRedStartsNoRound(): void
    {
        $this->checks->recordAgain(str_repeat(self::GREEN, 40), 'green-rerun-pending');
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->tick();
        $this->clock->modify('+31 minutes');
        $this->rerunBetweenTheWatcherAndTheLane('green-rerun-red', 'green-rerun-pending');

        $this->tick();

        self::assertSame([], $this->commands->started);
        self::assertSame(0, $this->entities->getRepository(StartedRound::class)->count([]));
    }

    public function testAHeadTheLaneAdmitsOnFinishedCiAfterTheWatcherReadItPendingStartsNoRound(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->rerunBetweenTheWatcherAndTheLane('green-rerun-pending', 'green');

        $this->tick();

        self::assertSame([], $this->commands->started);
        self::assertSame([LedgerEventKind::HeadPending], $this->ledger->kinds());
    }

    public function testAPendingHeadTheLaneAdmitsByAgeThatFailsToBootGoesBackAndIsNotReadAgain(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('8', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->tick();
        $this->clock->modify('+31 minutes');
        $this->queries->headBoot = BootOutcome::failed('The server did not start.');

        $this->tick();

        self::assertSame([], $this->commands->started);
        self::assertSame([LedgerEventKind::HeadPending, LedgerEventKind::HeadRed], $this->ledger->kinds());
        self::assertSame(0, $this->entities->getRepository(PendingHead::class)->count([]));
    }

    public function testAFailedAdmissionStartsNoRoundAndStillSettlesTheRedAndPendingHeads(): void
    {
        $admission = self::createStub(ReviewLaneAdmission::class);
        $admission->method('admit')->willThrowException(new RuntimeException('The lane store is down.'));
        $this->admission = $admission;
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'), RecordedForge::change('8', self::RED, '2026-11-02T09:00:00Z'), RecordedForge::change('9', self::PENDING, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame([], $this->commands->started);
        self::assertEqualsCanonicalizing([LedgerEventKind::HeadRed, LedgerEventKind::HeadPending], $this->ledger->kinds());
        self::assertIsArray(array_find($this->logger->logged, static fn (array $line): bool => 'The review lane could not admit heads, so no green head starts this tick.' === $line[0]));
    }

    public function testAGreenHeadTheLaneHandedOverGetsNoCiReadUntilItsEntryIsReturned(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->tickWhileTheLaneLockIsHeld();
        $queued = $this->queuedInTheReviewLane('7');
        self::assertTrue($this->reviewLaneHeads()->handOver($queued, $queued->looks, $this->clock->now()));
        $readsBefore = count($this->checks->asked);
        $this->clock->modify('+61 seconds');
        $this->tick();
        $this->clock->modify('+61 seconds');
        $this->tick();
        $readsWhileHandedOver = count($this->checks->asked) - $readsBefore;

        self::assertTrue($this->reviewLaneHeads()->returnHandedOver('alpha', new ChangeId('7'), $this->clock->now()));
        $this->tick();

        self::assertSame([0, 1], [$readsWhileHandedOver, count($this->commands->started)]);
    }

    #[TestWith([PushedHeadScreening::PastSplitTier, self::GREEN])]
    #[TestWith([PushedHeadScreening::PastSplitTier, self::RED])]
    #[TestWith([PushedHeadScreening::Unread, self::GREEN])]
    #[TestWith([PushedHeadScreening::Unread, self::RED])]
    public function testAHeadPastTheSplitTierOrUnmeasuredGetsNoCiReadSendBackOrRoundUntilItIsWithinTheLimit(PushedHeadScreening $screening, string $head): void
    {
        $this->screeningWith(static function () use (&$screening): PushedHeadScreening {
            return $screening;
        });
        $this->listing->opens('alpha', RecordedForge::change('7', $head, '2026-11-02T09:00:00Z'));

        $this->tick();
        $this->clock->modify('+61 seconds');
        $this->tick();

        $kept = [$this->checks->asked, $this->laneReads->asked, $this->commands->started, $this->ledger->kinds()];
        $screening = PushedHeadScreening::Within;
        $this->clock->modify('+61 seconds');
        $this->tick();

        self::assertSame([[[], [], [], []], true], [$kept, count($this->checks->asked) > 0]);
    }

    #[TestWith([self::GREEN])]
    #[TestWith([self::RED])]
    public function testAHeadWhoseSizeCannotBeReadFourTimesInARowIsHandedOverWithoutACiReadSendBackOrRound(string $head): void
    {
        $this->screeningWith(static fn (): PushedHeadScreening => throw new ForgeReadFailed('git ran out of time'));
        $this->listing->opens('alpha', RecordedForge::change('7', $head, '2026-11-02T09:00:00Z'));

        $this->tickEvery('+20 minutes', 4);

        self::assertSame([...array_fill(0, 3, LedgerEventKind::HeadFailed), LedgerEventKind::HeadHandedOver], $this->ledger->kinds());
        self::assertSame([4, [], [], []], [$this->ledger->payloads()[3]['failures'], $this->checks->asked, $this->laneReads->asked, $this->commands->started]);
    }

    #[TestWith([self::GREEN])]
    #[TestWith([self::RED])]
    public function testAHeadNotFetchedWhenItIsMeasuredWaitsForItsHeadAndCountsNoFailure(string $head): void
    {
        $open = RecordedForge::change('7', $head, '2026-11-02T09:00:00Z');
        $this->screeningWith(static fn (CommitId $asked): PushedHeadScreening => throw new ForgeReadFailed('The head is not in the local repository.', 0, new HeadNotFetched($asked)));
        $this->listing->opens('alpha', $open);

        $this->tickEvery('+61 seconds', 5);

        self::assertSame([array_fill(0, 5, LedgerEventKind::HeadPending), array_fill(0, 5, HeadPendingCause::HeadNotFetched->value)], [$this->ledger->kinds(), array_column($this->ledger->payloads(), 'cause')]);
        self::assertSame([0, [], [], []], [new PendingHeads($this->entities, $this->clock)->failuresOf('alpha', $open), $this->checks->asked, $this->laneReads->asked, $this->commands->started]);
    }

    public function testAHeadWhoseScreeningFailsBacksOffAloneAndTheNextHeadStartsItsRoundInTheSameTick(): void
    {
        $sizing = $this->createMock(PushedHeadSizing::class);
        $sizing->expects($this->exactly(2))->method('screen')->willReturnOnConsecutiveCalls($this->throwException(new LockWaitTimeoutException(Exception::new(new PDOException('database is locked')), null)), PushedHeadScreening::Within);
        $this->sizing = $sizing;
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'), RecordedForge::change('8', self::NEXT_GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame([[LedgerEventKind::HeadFailed, LedgerEventKind::RoundQueued], ['7', '8']], [$this->ledger->kinds(), array_column($this->ledger->payloads(), 'change')]);
    }

    public function testAHeadTooLargeToReadIsHandedOverInTheFirstTickAndTheNextTickReadsPastItsEarlierRoundToo(): void
    {
        $this->startRoundOnGreenHead();
        $large = RecordedForge::change('7', self::NEXT_GREEN, '2026-11-02T10:05:00Z');
        $this->sizing = new SizePushedHead(new OneChangeTooLargeToRead($large->head, new CommitId(str_repeat(self::MAIN, 40))), ['alpha' => ['repository' => '/nonexistent/alpha', 'base' => 'main', 'task' => 'Review it.']], new ReviewSizeLimits([]), $this->reviewLaneHeads(), $this->ledger, self::createStub(IssueOfChange::class), new QueuedSizeHandOvers(), $this->clock, new NullLogger());
        $this->handler = $this->handler();
        $this->listing->opens('alpha', $large, RecordedForge::change('8', self::RED, '2026-11-02T10:05:00Z'));
        $this->clock->modify('+61 seconds');
        $readsOfTheEarlierRound = count($this->checks->asked);

        $this->tick();

        $first = array_count_values(array_map(static fn (LedgerEventKind $kind): string => $kind->value, $this->ledger->kinds()));
        $readsBefore = count($this->checks->asked);
        self::assertSame([1, 0, true], [$first[LedgerEventKind::HeadSplitRequested->value] ?? 0, $first[LedgerEventKind::HeadFailed->value] ?? 0, $this->queuedInTheReviewLane('7')->handedOverAt instanceof DateTimeImmutable]);
        self::assertGreaterThan($readsOfTheEarlierRound, $readsBefore, 'The other head was not decided in the same tick.');

        // Not fetched stands for not readable here, because the check of the earlier head's round reads the same change and fails the same way.
        $this->queries->fetched = false;
        $this->listing->opens('alpha', $large, RecordedForge::change('9', self::RED, '2026-11-02T10:10:00Z'));
        $this->clock->modify('+61 seconds');

        $this->tick();

        self::assertGreaterThan($readsBefore, count($this->checks->asked));
        self::assertCount(1, array_keys($this->ledger->kinds(), LedgerEventKind::HeadSplitRequested, true));
    }

    public function testAHeadThatCannotBeMeasuredStillSendsTheWithdrawalItOwes(): void
    {
        $this->failToWithdrawOnARefusedHead();
        $this->screeningWith(static fn (): PushedHeadScreening => throw new ForgeReadFailed('git ran out of time'));
        $this->clock->modify('+10 minutes');
        $sentBefore = $this->commands->markedStale;

        $this->tick();

        self::assertSame(['round-1'], array_values(array_unique($this->commands->markedStale)));
        self::assertCount(count($sentBefore) + 1, $this->commands->markedStale);
    }

    public function testAHeadThatCannotBeMeasuredAndWhoseWithdrawalIsRefusedCountsOneFailureATick(): void
    {
        $this->failToWithdrawOnARefusedHead();
        $refused = RecordedForge::change('7', self::GREEN, '2026-11-02T10:05:00Z');
        $failuresBefore = new PendingHeads($this->entities, $this->clock)->failuresOf('alpha', $refused);
        $this->commands->markFailure = new RuntimeException('the review database is still down');
        $this->screeningWith(static fn (): PushedHeadScreening => throw new ForgeReadFailed('git ran out of time'));
        $this->clock->modify('+10 minutes');

        $this->tick();

        self::assertSame($failuresBefore + 1, new PendingHeads($this->entities, $this->clock)->failuresOf('alpha', $refused));
        self::assertStringContainsString('the review database is still down', json_encode(array_last($this->ledger->payloads()), JSON_THROW_ON_ERROR));
    }

    public function testAHandedOverHeadGetsNoCiReadButItsOwedWithdrawalIsStillSent(): void
    {
        $this->failToWithdrawOnARefusedHead();
        $this->queries->headBoot = BootOutcome::booted();
        $this->commands->markFailure = new RuntimeException('the review database is still down');
        $this->listing->opens('alpha', RecordedForge::change('7', self::NEXT_GREEN, '2026-11-02T10:10:00Z'));
        $this->clock->modify('+61 seconds');
        $this->tickWhileTheLaneLockIsHeld();
        $queued = $this->queuedInTheReviewLane('7');
        self::assertTrue($this->reviewLaneHeads()->handOver($queued, $queued->looks, $this->clock->now()));
        $this->commands->markFailure = null;
        $readsBefore = count($this->checks->asked);

        $this->clock->modify('+10 minutes');
        $this->tick();

        self::assertSame([['round-1', 'round-1', 'round-1'], 0], [$this->commands->markedStale, count($this->checks->asked) - $readsBefore]);
    }

    public function testAVerdictPublishedAfterTheAdmissionHandsTheHeadOverWhenItUsesTheLastCycle(): void
    {
        $this->completedCycles = self::CYCLE_LIMIT - 1;
        $this->admission = $this->admittingThen($this->publishARequestForChanges(...));
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame([[], 0], [$this->commands->started, $this->entities->getRepository(StartedRound::class)->count([])]);
        self::assertNotNull($this->queuedInTheReviewLane('7')->handedOverAt);
        self::assertSame([['project' => 'alpha', 'change' => '7', 'head' => str_repeat(self::GREEN, 40), 'cause' => 'review_cycles', 'cycles' => self::CYCLE_LIMIT, 'limit' => self::CYCLE_LIMIT]], $this->cycleHandOvers());
    }

    public function testAnAdmittedHeadStillBelowTheCycleLimitStartsItsRound(): void
    {
        $this->completedCycles = self::CYCLE_LIMIT - 2;
        $this->admission = $this->admittingThen($this->publishARequestForChanges(...));
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame([1, [], null], [count($this->commands->started), $this->cycleHandOvers(), $this->reviewLaneHeads()->queued('alpha', new ChangeId('7'))]);
    }

    public function testAnAdmittedHeadWhoseVerdictIsBeingPublishedWaitsAndStartsOnALaterTick(): void
    {
        $holds = self::getContainer()->get(PublicationHolds::class);
        $hold = null;
        $this->admission = $this->admittingThen(static function () use ($holds, &$hold): void {
            $hold = $holds->tryToHold('alpha', '7');
        });
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();
        $startedWhileHeld = count($this->commands->started);
        self::assertNull($this->queuedInTheReviewLane('7')->handedOverAt);
        self::assertInstanceOf(LockInterface::class, $hold);
        $hold->release();
        $this->admission = null;
        $this->handler = $this->handler();
        $this->tick();

        self::assertSame([0, 1, []], [$startedWhileHeld, count($this->commands->started), $this->cycleHandOvers()]);
    }

    public function testAPullRequestClosedBetweenTheAdmissionAndTheTakeIsNotQueuedAgain(): void
    {
        $this->admission = $this->admittingThen(function (): void {
            $this->listing->opens('alpha');
            $this->tick();
        });
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame(['round-1'], array_column($this->commands->discarded, 'roundId'));
        self::assertNull($this->reviewLaneHeads()->queued('alpha', new ChangeId('7')));
    }

    public function testAPullRequestClosedBetweenTheGreenReadAndTheOfferIsNotQueuedAgain(): void
    {
        // Read once only, because the nested tick finds the head's lock held and reads no CI.
        $checks = self::createStub(HeadChecks::class);
        $checks->method('ciStateOf')->willReturnCallback(function (string $project, CommitId $head): CiState {
            $ci = $this->checks->ciStateOf($project, $head);
            $this->listing->opens('alpha');
            $this->tick();

            return $ci;
        });
        $this->watcherChecks = $checks;
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame([[], null], [$this->commands->started, $this->reviewLaneHeads()->queued('alpha', new ChangeId('7'))]);
    }

    public function testTwoOverlappingTicksHoldingDifferentHeadsEachStartTheirOwnRound(): void
    {
        $other = new LockFactory($this->locks)->createLock('watcher-change-'.hash('sha256', json_encode(['alpha', '8'], JSON_THROW_ON_ERROR)), autoRelease: false);
        self::assertTrue($other->acquire(false));
        $second = $this->handler();
        $this->admission = $this->admittingThen(static function () use ($other, $second): void {
            $other->release();
            $second(new WatchPullRequests('alpha'));
        });
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'), RecordedForge::change('8', self::GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame([2, []], [count($this->commands->started), $this->commands->discarded]);
    }

    public function testARedHeadWhoseFailedJobsTheLaneCannotCountStaysDueForTheLanesNextLook(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::RED, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertLessThanOrEqual($this->clock->now(), $this->queuedInTheReviewLane('7')->lookAgainAt);
    }

    public function testAHeadWhoseHandOverCannotBeReadStaysPendingWhileAnotherHeadStarts(): void
    {
        $admission = $this->admittingThen(static fn () => null);
        $answers = ['7' => static fn (): bool => false, '8' => static fn (): bool => throw new RuntimeException('The lane store is down.')];
        $admission->method('handedOver')->willReturnCallback(static fn (string $project, ChangeId $change): bool => $answers[$change->value]());
        $this->admission = $admission;
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'), RecordedForge::change('8', self::GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame([1, 1], [count($this->commands->started), $this->entities->getRepository(PendingHead::class)->count(['change' => '8'])]);
        self::assertIsArray(array_find($this->logger->logged, static fn (array $line): bool => 'Could not read whether the review lane handed a head over, so it stays pending for the next tick.' === $line[0]));
    }

    public function testAHeadThatReturnsAndFailsToBootWithdrawsTheApprovalsOfItsRoundAlreadyFoundStale(): void
    {
        $this->startRoundOnGreenHead();
        $this->queries->move = new HeadMove(HeadMoveKind::Commits, new Paths('src/Feature.php'));
        $this->listing->opens('alpha', RecordedForge::change('7', self::NEXT_GREEN, '2026-11-02T10:05:00Z'));
        $this->tick();
        $this->queries->headBoot = BootOutcome::failed('The server did not start.');
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T10:10:00Z'));

        $this->tick();

        self::assertContains('round-1', $this->commands->markedStale);
        self::assertSame(1, $this->staleLinesOf('round-1'));
    }

    public function testAHeadThatFailsToBootAgainIsNotWithdrawnASecondTime(): void
    {
        $this->startRoundOnGreenHead();
        $this->queries->headBoot = BootOutcome::failed('The server did not start.');
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T10:05:00Z'));
        $this->tick();
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T10:10:00Z'));

        $this->tick();

        self::assertSame(['round-1'], $this->commands->markedStale);
        self::assertSame(1, $this->staleLinesOf('round-1'));
    }

    public function testAReturningHeadThatFailsToBootIsWithdrawnAlthoughTheStaleCheckOfTheHeadBetweenFails(): void
    {
        $this->returnToAHeadThatFailsToBootWhileTheStaleCheckOfTheHeadBetweenFails();

        self::assertSame(['round-1'], $this->commands->markedStale);
    }

    public function testAReturningHeadThatFailsToBootStaysDueWhileTheStaleCheckOfTheHeadBetweenFails(): void
    {
        $this->returnToAHeadThatFailsToBootWhileTheStaleCheckOfTheHeadBetweenFails();

        self::assertSame(LedgerEventKind::HeadFailed, array_last($this->ledger->kinds()));
        self::assertSame(1, $this->entities->getRepository(PendingHead::class)->count([]));
    }

    public function testAReturningHeadThatFailedToBootIsWithdrawnWhenItsNextBootCrashes(): void
    {
        $this->returnToAHeadThatFailsToBootWhileTheStaleCheckOfTheHeadBetweenFails();
        $this->queries->fetched = true;
        $this->queries->headBoot = BootOutcome::crashed('composer could not run');

        $this->clock->modify('+61 seconds');
        $this->tick();

        self::assertSame(['round-1'], $this->commands->markedStale);
    }

    public function testAReturningHeadThatFailedToBootIsWithdrawnWhenItsNextBootPasses(): void
    {
        $this->returnToAHeadThatFailsToBootWhileTheStaleCheckOfTheHeadBetweenFails();
        $this->queries->fetched = true;
        $this->queries->headBoot = BootOutcome::booted();

        $this->clock->modify('+61 seconds');
        $this->tick();

        self::assertSame(['round-1'], $this->commands->markedStale);
    }

    public function testAHeadWhoseBootCrashesStillStartsItsRound(): void
    {
        $this->queries->headBoot = BootOutcome::crashed('composer could not run');
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertCount(1, $this->commands->started);
    }

    public function testAHeadThatFailsToBootStillStartsItsRoundWhenMainDoesNotBootEither(): void
    {
        $this->queries->mainBoot = BootOutcome::failed('main is broken');
        $this->queries->headBoot = BootOutcome::failed('The server did not start.');
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertCount(1, $this->commands->started);
        self::assertSame([LedgerEventKind::RoundQueued], $this->ledger->kinds());
    }

    public function testAGateThatCrashesNeverStopsTheReview(): void
    {
        $this->queries->gateDown = true;
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertCount(1, $this->commands->started);
        self::assertSame([LedgerEventKind::RoundQueued], $this->ledger->kinds());
        self::assertTrue(array_any($this->logger->logged, static fn (array $line): bool => 'The boot gate failed, so the review starts without it.' === $line[0]));
    }

    // Two ticks, because the second must find each attempt recorded and write nothing more (#5287).
    public function testATickWithoutOpenPullRequestsRecordsEachNewAttemptOfMainsCheckOnceOverTwoTicks(): void
    {
        $durations = self::createStub(MainCheckDurations::class);
        $durations->method('completedRunsOn')->willReturn([new MainCiRun(30, 2), new MainCiRun(29, 1)]);
        $durations->method('checkOf')->willReturnOnConsecutiveCalls(new MainCheckDuration(new DateTimeImmutable('2026-11-02T09:30:00+00:00'), 1000), null);
        $this->mainCheckDurations = $durations;
        $this->handler = $this->handler();

        $this->tick();
        $this->tick();

        self::assertSame([['project' => 'alpha', 'run' => 30, 'attempt' => 2, 'completed_at' => '2026-11-02T09:30:00+00:00', 'seconds' => 1000], ['project' => 'alpha', 'run' => 29, 'attempt' => 1, 'completed_at' => null, 'seconds' => null]], $this->ledger->payloads());
        self::assertSame(['main-check:5:alpha:30:2', 'main-check:5:alpha:29:1'], $this->ledger->subjects());
    }

    public function testATickWhoseReadOfMainsChecksFailsStillLooksAtItsHeadsAndLogsWhy(): void
    {
        $durations = self::createStub(MainCheckDurations::class);
        $durations->method('completedRunsOn')->willThrowException(new ForgeReadFailed('GitHub answered 502 to a read of the runs.'));
        $this->mainCheckDurations = $durations;
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame([LedgerEventKind::HeadPending], $this->ledger->kinds());
        self::assertContains('The check durations of the main branch of {project} stay as recorded until the next tick, because they could not be read or recorded.', array_column($this->logger->logged, 0));
    }

    public function testATickWhoseMainChecksLockCannotBeGivenBackStillLooksAtItsHeadsAndLogsWhy(): void
    {
        $this->mainCheckLocks = new LockFactory(new ReleaseFailingStore());
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame([LedgerEventKind::HeadPending], $this->ledger->kinds());
        self::assertContains('The check durations of the main branch of {project} stay as recorded until the next tick, because they could not be read or recorded.', array_column($this->logger->logged, 0));
    }

    // The tick reads the pull requests the last listing recorded before it lists again, so the check of a pull request first listed by one tick is recorded by the next (#5288).
    public function testAnOpenPullRequestsCheckIsRecordedOnTheTickAfterItWasListed(): void
    {
        $durations = self::createStub(MainCheckDurations::class);
        $durations->method('completedRunsOfChange')->willReturn([new MainCiRun(52, 1)]);
        $durations->method('checkOf')->willReturn(new MainCheckDuration(new DateTimeImmutable('2026-11-02T09:30:00+00:00'), 1250));
        $this->mainCheckDurations = $durations;
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));

        $this->tick();
        self::assertNotContains(LedgerEventKind::PullRequestCheckMeasured, $this->ledger->kinds());
        $this->tick();

        self::assertContains('pull-request-check:5:alpha:1:1:52:1', $this->ledger->subjects());
    }

    public function testATickWhoseReadOfAPullRequestsChecksFailsStillLooksAtItsHeadsAndLogsWhy(): void
    {
        $durations = self::createStub(MainCheckDurations::class);
        $durations->method('completedRunsOfChange')->willThrowException(new ForgeReadFailed('GitHub answered 502 to a read of the runs.'));
        $this->mainCheckDurations = $durations;
        $this->handler = $this->handler();
        new SeenListings($this->entities, new LockFactory(new InMemoryStore()))->record('alpha', [RecordedForge::change('1', self::GREEN, '2026-11-02T08:00:00Z')], null);
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));

        $this->tick();

        self::assertSame([LedgerEventKind::HeadPending], $this->ledger->kinds());
        self::assertContains('The check durations of the open pull requests of {project} stay as recorded until the next tick, because they could not be read or recorded.', array_column($this->logger->logged, 0));
    }

    protected function setUp(): void
    {
        $this->sizing = new WithinTheSizeLimit();
        $this->recovery = new RecordingReviewCycleRecovery();
        $this->sizeRecovery = new RecordingSizeHandOverRecovery();
        $this->bootRecovery = new RecordingBootHandOverRecovery();
        $this->publication = new RecordingVerdictPublicationRecovery();
        $this->roundRecovery = new RecordingReviewRoundRecovery();
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        $this->entities = $entities;
        EmptyDatabase::rowsIn(self::getContainer());
        $this->stalledRounds = new StalledRounds();
        $this->listing = new RecordedForge();
        $this->checks = new RecordedChecks([str_repeat(self::PENDING, 40) => 'pending', str_repeat(self::GREEN, 40) => 'green', str_repeat(self::RED, 40) => 'red', str_repeat(self::NEXT_GREEN, 40) => 'rerun']);
        $this->laneReads = new LaneReadsOfRecordedChecks($this->checks);
        $this->commands = new RecordingCommandBus();
        $this->ledger = new InMemoryLedger();
        $this->clock = new MockClock('2026-11-02T10:00:00+00:00');
        $this->network = new FlippableOutageStatus();
        $this->connectivity = new ScriptedConnectivity();
        $recorded = new VerdictIdentity(new CommitRange(new CommitId(str_repeat(self::BASE, 40)), new CommitId(str_repeat(self::GREEN, 40))), ReviewTerms::of('Review it.', 'bin/check', $this->panel()));
        $this->queries = new StandingQueryBus($recorded, $entities);
        $this->locks = new BeforeChangeLockStore();
        $this->logger = new RecordingLogger();
        $this->steering = new Labels();
        $this->statusLabels = new RecordedStatusLabels();
        $this->ownerApprovals = new RecordedOwnerApprovals();
        $latest = self::createStub(LatestRoundStatus::class);
        $latest->method('of')->willReturnCallback(fn (): ReviewStatus => $this->roundStatus);
        $this->latest = $latest;
        $this->forgeWrites = new RecordingForgeWrites();
        $this->mainCheckDurations = self::createStub(MainCheckDurations::class);
        $this->handler = $this->handler();
    }

    private function judgedRound(RoundFixture $fixture): string
    {
        $vendor = new VerdictPerRole([]);
        $roundId = $fixture->startFor(RoundFixture::CHANGE, $fixture->bus, 2);
        foreach ($fixture->bus->messages as $message) {
            $fixture->deliver($message, $vendor);
        }
        foreach ($fixture->judgings() as $judging) {
            $fixture->judge($vendor)($judging);
        }

        return $roundId;
    }

    private function moveFromGreenToNextGreenAndBack(): void
    {
        $this->startRoundOnGreenHead();
        $this->queries->move = new HeadMove(HeadMoveKind::Commits, new Paths('src/Feature.php'));
        $this->listing->opens('alpha', RecordedForge::change('7', self::NEXT_GREEN, '2026-11-02T10:05:00Z'));
        $this->tick();
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T10:10:00Z'));

        $this->tick();
    }

    // A, then B, then A failing to boot while the repository cannot be read, so the stale check of B's open round throws in the tick that refuses A.
    private function returnToAHeadThatFailsToBootWhileTheStaleCheckOfTheHeadBetweenFails(): void
    {
        $this->startRoundOnGreenHead();
        $this->queries->move = new HeadMove(HeadMoveKind::Commits, new Paths('src/Feature.php'));
        $this->listing->opens('alpha', RecordedForge::change('7', self::NEXT_GREEN, '2026-11-02T10:05:00Z'));
        $this->tick();
        $this->queries->headBoot = BootOutcome::failed('The server did not start.');
        $this->queries->fetched = false;
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T10:10:00Z'));

        $this->tick();
    }

    private function failToWithdrawOnARefusedHead(): void
    {
        $this->startRoundOnGreenHead();
        $this->queries->headBoot = BootOutcome::failed('The server did not start.');
        $this->commands->markFailure = new RuntimeException('the review database is down');
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T10:05:00Z'));
        $this->tick();
        $this->commands->markFailure = null;
    }

    private function staleLinesOf(string $round): int
    {
        $lines = 0;

        foreach ($this->ledger->kinds() as $index => $kind) {
            if (LedgerEventKind::VerdictsStale === $kind && $round === $this->ledger->payloads()[$index]['round']) {
                ++$lines;
            }
        }

        return $lines;
    }

    // Change 7's round (round-1) takes the only slot on the first tick, so change 8's green head stays queued behind it on the second, because no slot is free.
    private function fillTheOnlyReviewSlotAndQueueAnotherGreenHead(): void
    {
        $this->reviewSlots = 1;
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->tick();
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'), RecordedForge::change('8', self::GREEN, '2026-11-02T09:05:00Z'));
        $this->clock->modify('+61 seconds');
        $this->tick();
    }

    // Made due again as intakt:review:retry does, because otherwise no tick would look at the head and nothing would try to boot it.
    private function retryTheEndedRoundOfAHeadThatConflictsWithMain(): void
    {
        $this->startRoundOnGreenHead();
        $this->entities->getConnection()->transactional(fn () => $this->reviewSlots()->ended('round-1'));
        $this->startedRounds()->requestRetry($this->roundOfTheGreenHead());
        new PendingHeads($this->entities, $this->clock)->enqueue('alpha', [RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z')]);
        $this->conflictsWithMain = true;
    }

    private function roundOfTheGreenHead(): StartedRound
    {
        $round = $this->startedRounds()->roundAt('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        self::assertInstanceOf(StartedRound::class, $round);

        return $round;
    }

    private function startedRounds(): StartedRounds
    {
        $retries = self::createStub(ReviewRetries::class);
        $retries->method('verdictAt')->willReturn(HeadVerdict::unpublished());

        return new StartedRounds($this->entities, new PendingHeads($this->entities, $this->clock), new DiscardedRounds($this->commands, $this->logger), $retries);
    }

    private function hasStartedRound(string $change): bool
    {
        return 0 < $this->entities->getRepository(StartedRound::class)->count(['project' => 'alpha', 'change' => $change]);
    }

    // The hold must follow a real review round, because a hold of a head no round reviewed would hide the case the tests prove.
    private function reviewedGreenHeadHeldForAnOutsideChange(): HeldHeads
    {
        $holds = $this->heldHeadsOnSqlite();
        $this->startRoundOnGreenHead();
        $holds->hold(new ReworkRequest('alpha', 7), new PullRequestHead(new ChangeId('7'), new CommitId(str_repeat(self::GREEN, 40))), HoldReason::OutsideChange);

        return $holds;
    }

    // The production holds on the SQLite ledger, wired into the tick, because the release reads the holds of a project by kind, which the in-memory ledger does not answer.
    private function heldHeadsOnSqlite(): HeldHeads
    {
        $branches = self::createStub(ForgeBranches::class);
        $branches->method('branches')->willReturnCallback(fn (): array => [new ForgeBranch('main', new CommitId(str_repeat($this->mainCommit, 40)), true, true, false)]);
        $forge = self::createStub(ProjectForgeBranches::class);
        $forge->method('of')->willReturn($branches);
        $holds = new HeldHeads($this->sqliteLedger(), new MainHead([$forge]), new LockFactory(new InMemoryStore()), new NullLogger());
        $this->reworkHolds = $holds;
        $this->handler = $this->handler();

        return $holds;
    }

    private function sqliteLedger(): Ledger
    {
        $ledger = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);

        return $ledger;
    }

    private function startRoundOnGreenHead(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->tick();
    }

    // The round's head queued again, so its lane row is still there when the relisted head fails to boot.
    private function relistAReviewedHeadThatFailsToBoot(): void
    {
        $this->relistAReviewedHeadWithoutALaneEntryThatFailsToBoot();
        $this->pushedHeads()->queue('alpha', new ChangeId('7'), new CommitId(str_repeat(self::GREEN, 40)));
    }

    private function relistAReviewedHeadWithoutALaneEntryThatFailsToBoot(): void
    {
        $this->startRoundOnGreenHead();
        $this->queries->headBoot = BootOutcome::failed('The server did not start.');
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T10:05:00Z'));
    }

    /**
     * @return list<array{string, ?string}>
     */
    private function handedBackAfterFailedBoot(): array
    {
        return array_map(static fn (ReviewLaneHead $head): array => [$head->head, $head->bootFailure], $this->reviewLaneHeads()->handedBackAfterFailedBoot());
    }

    // The same head listed again under a task whose revision Review reads as changed, because a rework that changes only PR.md leaves the head where it was.
    private function rewriteTheText(): void
    {
        $this->description = 'The body, rewritten by the rework.';
        $this->queries->termsNow = ReviewTerms::of("feat: add the thing\n\n".$this->description."\n\nReview it.", 'bin/check', $this->panel());
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T10:05:00Z'));
    }

    // As Review appends it with the ask of a protected head, because a pending round waits on the owner only while the ledger holds the ask for the listed head.
    private function ownerAskedAt(RoundFixture $fixture, string $change, string $round): void
    {
        $fixture->askTheOwnerAt($change, str_repeat(self::GREEN, 40), $round);
    }

    /**
     * @return list<mixed>
     */
    private function approvedChanges(): array
    {
        $payloads = $this->ledger->payloads();

        return array_map(static fn (int $index): mixed => $payloads[$index]['change'] ?? null, array_keys($this->ledger->kinds(), LedgerEventKind::OwnerApprovedHead, true));
    }

    private function useLedger(InMemoryLedger $ledger): void
    {
        $this->ledger = $ledger;
        $this->handler = $this->handler();
    }

    private function greenSince(string $change): string
    {
        /** @var string|false $moment */
        $moment = $this->entities->getConnection()->fetchOne('SELECT green_since FROM watcher_seen_change WHERE project = ? AND change_ref = ?', ['alpha', $change]);

        return (string) $moment;
    }

    // A pending head whose scheduled row is gone while the listing stays unchanged and its read-again time has passed; each line has its own moment so the order is forced.
    private function stuckPendingHead(): void
    {
        $this->ledger = new InMemoryLedger(clock: $this->clock);
        $this->handler = $this->handler();
        $this->listing->opens('alpha', RecordedForge::change('1', self::PENDING, '2026-11-02T09:00:00Z'));
        $this->tick();
        $this->entities->getConnection()->executeStatement('DELETE FROM watcher_pending_head');
        $this->entities->clear();
        $this->clock->modify('+61 seconds');
    }

    private function lastReadOf(string $change): LastRead
    {
        return new ListedHeads($this->entities)->lastReadOf('alpha', $change) ?? self::fail('The pull request is listed.');
    }

    private function tick(): void
    {
        ($this->handler)(new WatchPullRequests('alpha'));
    }

    // A lane turn of its own between ticks, so a test can look at the queue while the watcher does not.
    /**
     * @return list<AdmittedHead>
     */
    private function admitToTheReviewLane(): array
    {
        return $this->reviewLaneAdmission()(1);
    }

    // The tick's own admission with a step of the test right after each admit(), so a test can force what another writer does between the admission and the take.
    /**
     * @param Closure(): mixed $after
     */
    private function admittingThen(Closure $after): ReviewLaneAdmission&Stub
    {
        $lane = $this->reviewLaneAdmission();
        $admission = self::createStub(ReviewLaneAdmission::class);
        $admission->method('admit')->willReturnCallback(static function (string $project, array $changes, int $freeSlots) use ($lane, $after): array {
            $admitted = $lane->admit($project, array_values(array_filter($changes, static fn (mixed $change): bool => $change instanceof ChangeId)), $freeSlots);
            $after();

            return $admitted;
        });
        $admission->method('takeAdmitted')->willReturnCallback(static fn (AdmittedReviewHead $admitted): bool => $lane->takeAdmitted($admitted));
        $admission->method('startWithCyclesLeft')->willReturnCallback(static function (AdmittedReviewHead $admitted, Closure $start) use ($lane): void {
            $lane->startWithCyclesLeft($admitted, $start);
        });

        return $admission;
    }

    // Under the publication lock the publish step holds, so the request for changes lands exactly as a real publication would.
    private function publishARequestForChanges(): void
    {
        $hold = self::getContainer()->get(PublicationHolds::class)->tryToHold('alpha', '7');
        self::assertNotNull($hold);
        ++$this->completedCycles;
        $hold->release();
    }

    /**
     * @return list<mixed>
     */
    private function cycleHandOvers(): array
    {
        return array_map(
            static fn (RecordedEvent $recorded): mixed => json_decode($recorded->event->payload, true, flags: JSON_THROW_ON_ERROR),
            [...$this->ledger->readOfKindAbout(LedgerEventKind::ReviewCyclesHandedOver, 'alpha')],
        );
    }

    // Built like the tick's own admission step, so a test that admits by hand chooses exactly what the tick would with the container's lane lock.
    private function reviewLaneAdmission(): AdmitToReviewLane
    {
        $look = new LookAtQueuedHead($this->laneReads, $this->reviewLaneHeads(), $this->clock, $this->logger, new HandleMissedCiStart(self::createStub(CiStartNudges::class), $this->reviewLaneHeads(), self::createStub(Ledger::class), $this->logger), new SendBackRedCi(new UncountedFailedJobs(), $this->reviewLaneHeads(), self::createStub(Ledger::class), self::createStub(ChangeRequests::class), self::createStub(PublicationHolds::class), StoredSerializerFactory::create(), $this->logger, NoTransientRetries::create($this->entities), NoMainToHold::create()), self::createStub(ChangeHeads::class), NoBlockerDetection::create(), NoBlockerDetection::holding(), $this->conflictPath());

        $requests = self::createStub(ChangeRequests::class);
        $requests->method('completedCycles')->willReturnCallback(fn (): int => $this->completedCycles);
        $cycles = new ReviewCycles($requests, self::getContainer()->get(PublicationHolds::class), $this->reviewLaneHeads(), $this->ledger, new QueuedCycleHandOvers(), $this->logger, self::CYCLE_LIMIT);

        return new AdmitToReviewLane($look, $this->reviewLaneHeads(), new ReviewAdmission(), $cycles, self::getContainer()->get(LockFactory::class), $this->clock);
    }

    // Every change has an issue, so a conflict sends the head back for a merge of main and needs no notice on the forge.
    private function conflictPath(): TakeConflictPath
    {
        $conflicts = self::createStub(HeadConflicts::class);
        $conflicts->method('conflictsAtHead')->willReturnCallback(fn (): bool => $this->conflictsWithMain);
        $issues = self::createStub(IssueOfChange::class);
        $issues->method('issueOf')->willReturn(6);

        return new TakeConflictPath($conflicts, $issues, new ConflictingFiles([], self::createStub(ChangedFilesBetween::class)), self::createStub(TaskComments::class), $this->reviewLaneHeads(), new InMemoryLedger(), new NullLogger());
    }

    // Queued by a tick whose CI read the forge pause refused, so the head stays pending and the next tick reads it again.
    private function queueGreenHeadWhileTheForgeIsPaused(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', self::GREEN, '2026-11-02T09:00:00Z'));
        $this->checks->pausedUntil = $this->clock->now()->modify('+30 minutes');
        $this->tick();
        $this->checks->pausedUntil = null;
        $this->clock->modify('+1 hour');
    }

    // The lane look reads the green CI and marks it while another turn holds the lane lock, so nothing is admitted and only the mark stays.
    private function markFinishedWhileTheLaneLockIsHeld(): void
    {
        $this->lookAtTheReviewLaneWhileItsLockIsHeld();

        self::assertNotNull($this->queuedInTheReviewLane('7')->ciFinishedAt, 'The look marked the head although nothing was admitted.');
    }

    // Another turn holds the lane lock, so the tick's admission marks a finished head and admits nothing.
    private function tickWhileTheLaneLockIsHeld(): void
    {
        $lane = self::getContainer()->get(LockFactory::class)->createLock(AdmitToReviewLane::LANE_LOCK);
        self::assertTrue($lane->acquire(false));

        try {
            $this->tick();
        } finally {
            $lane->release();
        }
    }

    // The newer head is queued as a listing would, right before the round start's own re-queue, so the conditional write must leave it.
    private function requeueRightAfterAListingQueued(string $newer): void
    {
        $lane = $this->pushedHeads();
        $requeue = self::createStub(ReviewLaneQueue::class);
        $requeue->method('requeueUnlessSuperseded')->willReturnCallback(static function (string $project, ChangeId $change, CommitId $head) use ($lane, $newer): void {
            $lane->queue($project, $change, new CommitId(str_repeat($newer, 40)));
            $lane->requeueUnlessSuperseded($project, $change, $head);
        });
        $this->requeue = $requeue;
        $this->handler = $this->handler();
    }

    // The lock held, so the look marks the green head finished and no choice moves it on.
    private function lookAtTheReviewLaneWhileItsLockIsHeld(): void
    {
        $lane = self::getContainer()->get(LockFactory::class)->createLock(AdmitToReviewLane::LANE_LOCK);
        self::assertTrue($lane->acquire(false));

        try {
            self::assertSame([], $this->admitToTheReviewLane());
        } finally {
            $lane->release();
        }
    }

    private function queuedInTheReviewLane(string $change): ReviewLaneHead
    {
        $queued = $this->reviewLaneHeads()->queued('alpha', new ChangeId($change));
        self::assertInstanceOf(ReviewLaneHead::class, $queued);

        return $queued;
    }

    private function rejectReviewLaneWrites(string $event = 'UPDATE'): void
    {
        $connection = $this->entities->getConnection();

        if (!$connection->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('The trigger that rejects the review lane write is written in SQLite.');
        }

        $connection->executeStatement(sprintf("CREATE TRIGGER reject_queue BEFORE %s ON review_lane_head BEGIN SELECT RAISE(ABORT, 'queue unavailable'); END", $event));
    }

    // On the container's lock factory, so a test can hold the start lock the way another project's tick does.
    private function reviewSlots(): ReviewSlots
    {
        return new ReviewSlots($this->entities, self::getContainer()->get(LockFactory::class), $this->reviewSlots, $this->stalledRounds, new DeployAdmission());
    }

    private function reviewLaneHeads(): ReviewLaneHeads
    {
        return new ReviewLaneHeads($this->entities);
    }

    private function causeOf(LedgerEventKind $kind): string
    {
        $line = array_search($kind, $this->ledger->kinds(), true);
        self::assertIsInt($line);

        $cause = $this->ledger->payloads()[$line]['cause'];
        self::assertIsString($cause);

        return $cause;
    }

    private function tickEvery(string $interval, int $ticks): void
    {
        foreach (range(1, $ticks) as $ignored) {
            $this->tick();
            $this->clock->modify($interval);
        }
    }

    private function installWideThatCannotRecordAHold(): InstallWideFailures
    {
        $installWide = self::createStub(InstallWideFailures::class);
        $installWide->method('lockStoreFailed')->willThrowException(new RuntimeException('the hold cannot be written'));

        return $installWide;
    }

    private function loggedTheUnwrittenHold(): bool
    {
        return array_any($this->logger->logged, static function (array $line): bool {
            $exception = $line[1]['exception'] ?? null;

            return $exception instanceof RuntimeException && 'the hold cannot be written' === $exception->getMessage();
        });
    }

    private function tickFailingWith(string $reason): void
    {
        try {
            $this->tick();
            self::fail('The failed status reconcile was swallowed.');
        } catch (ForgeReadFailed $failure) {
            self::assertSame($reason, $failure->getMessage());
        }
    }

    private function tickExpectingFailure(): void
    {
        try {
            $this->tick();
            self::fail('The line the ledger refused was swallowed.');
        } catch (WatcherEventNotRecorded) {
            // Expected: a line the ledger cannot take fails the tick, so the step is tried again.
        }
    }

    /**
     * @param Closure(CommitId): PushedHeadScreening $screen
     */
    private function screeningWith(Closure $screen): void
    {
        $sizing = self::createStub(PushedHeadSizing::class);
        $sizing->method('screen')->willReturnCallback(static fn (string $project, ChangeId $change, CommitId $head): PushedHeadScreening => $screen($head));
        $this->sizing = $sizing;
        $this->handler = $this->handler();
    }

    // Chained under the read failure, because LocalGitForge throws the wait so.
    private function headNotFetched(): Closure
    {
        return static fn (StartReviewAtHead $command) => throw new ForgeReadFailed('The head is not in the local repository.', 0, new HeadNotFetched($command->head));
    }

    private function failAlways(): Closure
    {
        return static fn () => throw new RuntimeException('the bus is down');
    }

    // Two recordings of the same commit, one for the watcher and one for the lane right after it, because a CI rerun can land between the two reads.
    private function rerunBetweenTheWatcherAndTheLane(string $watcherReads, string $laneReads, ?string $onlyHead = null): void
    {
        $this->watcherChecks = new RerunBetweenTheWatcherAndTheLane($this->checks, $watcherReads, $laneReads, $onlyHead);
        $this->handler = $this->handler();
    }

    private function readAgainAtOf(string $change): string
    {
        $this->entities->clear();
        $readAgainAt = $this->entities->getConnection()->fetchOne('SELECT read_again_at FROM watcher_pending_head WHERE change_ref = ?', [$change]);
        self::assertIsString($readAgainAt, 'The head is still pending.');

        return $readAgainAt;
    }

    // Read with plain SQL after a clear, because only what reached the database counts.
    private function storedStale(string $head): bool
    {
        $this->entities->clear();

        return (bool) $this->entities->getConnection()->fetchOne('SELECT stale FROM watcher_started_round WHERE head = ?', [str_repeat($head, 40)]);
    }

    // Rebuilds the handler, because the watched projects take their title reader when it is built.
    private function titleCannotBeRead(): void
    {
        $this->titleReader = self::createStub(ChangeTexts::class);
        $this->titleReader->method('publishedOf')->willThrowException(new ForgeReadFailed('Title unavailable'));
        $this->handler = $this->handler();
    }

    // Another title on every read, as when a person edits it while a tick settles the head, so a test sees which read a task holds.
    private function titleEditedOnEveryRead(): void
    {
        $reads = 0;
        $this->titleReader = self::createStub(ChangeTexts::class);
        $this->titleReader->method('publishedOf')->willReturnCallback(function () use (&$reads): ChangeText {
            return new ChangeText(sprintf('feat: add the thing (read %d)', ++$reads), 'The body.');
        });
        $this->handler = $this->handler();
    }

    // The waits may go to their own pending heads, so a test can break the wait for a forge pause and nothing else.
    private function handler(?InstallWideFailures $installWide = null, ?PendingHeads $waits = null, ?PendingHeads $backOffs = null): WatchPullRequestsHandler
    {
        $locks = new LockFactory($this->locks);
        $ledger = new WatcherLedger($this->ledger);
        $logger = $this->logger;
        $pending = new PendingHeads($this->entities, $this->clock);
        $rounds = $this->startedRounds();
        $find = new FindChangedPullRequests($this->listing, new SeenListings($this->entities, $locks), $logger);
        $doctrine = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $doctrine);
        $redactor = self::createStub(Redactor::class);
        $redactor->method('redact')->willReturnArgument(0);
        $installWide ??= new DoctrineInstallWideFailures($this->entities, $doctrine, new DoctrineHolds($this->entities, $this->clock), $this->clock, $logger);
        $slots = $this->reviewSlots();
        $backOff = new HeadBackOff(new FailedHeads($backOffs ?? $pending, $ledger, $this->clock, $redactor, $this->entities->getConnection(), $installWide, $logger, $doctrine, $slots), $waits ?? $pending, $doctrine, $logger, $this->connectivity);
        $decisions = new HeadDecisions(new AdmitHeads($this->watcherChecks ?? $this->checks, $this->listing, new AdmissionDecision(), $this->clock, $logger), new AdmissionDecision(), $backOff, new HeadCiObservations($this->entities, $this->clock));
        $steering = self::createStub(ChangeLabels::class);
        $steering->method('steeringOf')->willReturnCallback(fn (): Labels => $this->steering);
        $admission = $this->admission ?? $this->reviewLaneAdmission();
        $starts = new RoundStarts($this->commands, $rounds, $ledger, $steering, GuardOverTheNetwork::of($this->network, $this->clock), $admission, $this->requeue ?? $this->reviewLane ?? new QueuePushedHead($this->reviewLaneHeads(), $this->clock, $logger, new NothingLands()), new ClosedPullRequestStop(self::createStub(PullRequestStates::class), $logger), $slots, new ReadyReviewProxy());
        // Main's boot and canary lines go to ledgers of their own, because each test reads only the lines of the heads it settles.
        $authors = self::createStub(AuthorTrust::class);
        $authors->method('isAuthorTrusted')->willReturnCallback(fn (): bool => $this->trustCheckDown ? throw new RuntimeException('The permission API is down.') : $this->authorTrusted);
        $gate = new BootGate($this->queries, $authors, new BootResults($this->queries, $this->entities, $this->clock, new WatcherLedger(new InMemoryLedger()), $redactor, $logger, $doctrine, new LockFactory(new InMemoryStore())), $ledger, $logger, self::createStub(JobImages::class), new ProbeCanaries(new PassingCanaryBus(), new WatcherLedger(new InMemoryLedger()), $redactor, $logger, new MainCanaryClaims($this->entities, $this->clock)), new BootRetries($this->ledger), $this->clock);
        $cancelled = new CancelledHeadStatus(new PublishedReviews(new ConfiguredProjectModes(['alpha' => $this->mode]), new HandedOverChanges(new InMemoryLedger())), $ledger, $this->forgeWrites, $rounds, $this->entities, $logger);
        $settle = new SettleHeads(new SettleHead($gate, new StaleVerdicts($this->queries, $this->commands, $rounds, $ledger, self::createStub(OpenFindingsWrites::class)), new HeadsWithoutRound($ledger, $pending, $this->reviewLane ?? new QueuePushedHead($this->reviewLaneHeads(), $this->clock, $logger, new NothingLands())), $starts, $cancelled, new BootRetries($this->ledger)), $starts, $backOff, $decisions);
        $texts = self::createStub(ChangeTexts::class);
        $texts->method('publishedOf')->willReturnCallback($this->publishedText(...));
        $projects = new WatchedProjects(['alpha' => ['repository' => 'repo', 'base' => 'main', 'task' => 'Review it.']], $this->titleReader ?? $texts, $authors, $logger);
        // Without opening records the recognition writes to a ledger of its own, because those tests read only the lines of the heads.
        $recognition = $this->openings instanceof Ledger ? new ChangesHandedToIntakt($this->openings, $ledger, $this->authorship ?? self::createStub(ChangeAuthorship::class), $logger, $this->commands) : new ChangesHandedToIntakt(new InMemoryLedger(), new WatcherLedger(new InMemoryLedger()), $this->authorship ?? self::createStub(ChangeAuthorship::class), $logger, $this->commands);

        $statuses = new StatusMirrors($find, new StartedRounds($this->roundLookups(), $pending, new DiscardedRounds($this->commands, $logger)), new RoundStatusMirror($this->latest, new LockFactory(new InMemoryStore()), $logger, $this->statusLabels), new OwnerApprovedHeads(new WatchedHeads($this->ledger), $this->ownerApprovals, self::getContainer()->get(PublicationHolds::class), $ledger, $redactor, new OwnerDecisionReads(new ArrayAdapter(), $this->clock)), self::createStub(EarlyOwnerAskRecovery::class), $this->recovery, $this->sizeRecovery, $this->bootRecovery, $this->publication, $this->roundRecovery, $logger);

        $slowChecks = new SlowCheckLedger($this->ledger);
        $slowCheckIssue = new SlowCheckIssue(self::createStub(MainCheckAlerts::class), $slowChecks, new LockFactory(new InMemoryStore()), $logger);
        $slowCheckDetails = new SlowCheckDetails(self::createStub(CheckTestReports::class), $logger);

        return new WatchPullRequestsHandler($projects, new ChangedHeads($find, $pending, $ledger, $this->entities->getConnection(), $recognition, $this->reviewLane ?? new QueuePushedHead($this->reviewLaneHeads(), $this->clock, $logger, new NothingLands()), $this->closedHeads ?? new ForgetClosedHeads(new ClosedChangeHeads($this->entities), $logger), $slots, $rounds, $this->clock, $logger), new LookAtHeads(new HeadLocks($pending, $locks, $installWide, $logger), $decisions, $admission, $settle, $logger, $slots, $this->sizing, $backOff), $statuses, $this->connectivity, new MainChecks($this->mainCheckDurations, $ledger, $this->mainCheckLocks ?? new LockFactory(new InMemoryStore()), $logger, new SlowMainChecks($slowCheckIssue, $slowCheckDetails, $slowChecks, $logger)), new PullRequestChecks($this->mainCheckDurations, $find, $ledger, new LockFactory(new InMemoryStore()), new ArrayAdapter(), $this->clock, $logger, new SlowPullRequestChecks($slowCheckIssue, $slowCheckDetails, $slowChecks, $logger)), $this->reworkHolds ?? self::createStub(ReworkHolds::class), $this->mainAudits ?? self::createStub(MainAudits::class));
    }

    private function pushedHeads(LandingQueue $landing = new NothingLands()): QueuePushedHead
    {
        return new QueuePushedHead($this->reviewLaneHeads(), $this->clock, $this->logger, $landing);
    }

    // Handled at once instead of by a worker, because the test looks at what the next tick finds.
    private function busOfUnlandedMerges(): MessageBus
    {
        $find = new FindChangedPullRequests($this->listing, new SeenListings($this->entities, new LockFactory($this->locks)), $this->logger);
        $handler = new ReviewUnlandedMergeHandler($find, new PendingHeads($this->entities, $this->clock), $this->entities->getConnection());

        return new MessageBus([new HandleMessageMiddleware(new HandlersLocator([MergeLeftUnlanded::class => [$handler]]), true)]);
    }

    private function landingLocks(): LandingJobLocks
    {
        return new LandingJobLocks(new LockFactory(new InMemoryStore()));
    }

    // The production landing queue on the watcher's database, because the listing must consult the real slot; change 7's reviewed green head holds it in turn 1.
    private function greenHeadOfSevenHoldingTheLandingSlot(): LandingSlots
    {
        $slots = new LandingSlots($this->entities->getConnection());
        // A bus without handlers, because the landing job itself is not under test here.
        $landing = new HandReadyHead($slots, new LandingTurns($slots, LedgerLandingOrder::over($this->sqliteLedger()), $this->sqliteLedger(), new MessageBus(), $this->clock, $this->landingLocks()), $this->clock);
        $landing->handReadyHead('alpha', new ChangeId('7'), new CommitId(str_repeat(self::GREEN, 40)));
        $this->reviewLane = $this->pushedHeads($landing);
        $this->handler = $this->handler();

        return $slots;
    }

    private function landingTurnWithAGreenMerge(): LandingSlots
    {
        return $this->landingTurnWithMerge(self::NEXT_GREEN);
    }

    private function landingTurnWithMerge(string $merge): LandingSlots
    {
        $this->startRoundOnGreenHead();
        $slots = $this->greenHeadOfSevenHoldingTheLandingSlot();
        self::assertTrue($slots->keepPreparedMerge('alpha', 1, str_repeat($merge, 40)));
        $this->queries->move = new HeadMove(HeadMoveKind::Rewritten, new Paths());

        return $slots;
    }

    // On a bus without handlers, because the test itself decides when the message arrives.
    private function endTheLandingTurnOf(LandingSlots $slots): void
    {
        $holder = $slots->holderOf('alpha');
        self::assertNotNull($holder);
        self::assertTrue(new LandingTurns($slots, LedgerLandingOrder::over($this->sqliteLedger()), $this->sqliteLedger(), new MessageBus(), $this->clock, $this->landingLocks())->releaseTurn($holder, LandingRelease::MergedHeadCiFailed));
    }

    private function deliverTheUnlandedMerge(string $merge = self::NEXT_GREEN): void
    {
        $this->busOfUnlandedMerges()->dispatch(new MergeLeftUnlanded('alpha', '7', str_repeat($merge, 40)));
    }

    /**
     * @return list{list<mixed>, list<mixed>}
     */
    private function laneAndPendingHeadsOfSeven(): array
    {
        $connection = $this->entities->getConnection();

        return [$connection->fetchFirstColumn("SELECT head FROM review_lane_head WHERE change_id = '7'"), $connection->fetchFirstColumn("SELECT head FROM watcher_pending_head WHERE change_ref = '7'")];
    }

    private function acknowledgedHeadOfSeven(): mixed
    {
        return $this->entities->getConnection()->fetchOne("SELECT queued_head FROM watcher_seen_change WHERE change_ref = '7'");
    }

    // The pending row is counted before one more tick and the lane entry after it, because that tick queues what the message left unacknowledged.
    private function assertTheReviewLaneKeepsItsAnswerOnTheMerge(): void
    {
        $merged = str_repeat(self::NEXT_GREEN, 40);
        self::assertSame([str_repeat(self::GREEN, 40), $merged], array_map(static fn (StartReviewAtHead $start): string => $start->head->hash, $this->commands->started), 'The round of the merge started before the message.');
        $pending = $this->entities->getRepository(PendingHead::class)->count([]);
        $acknowledged = $this->acknowledgedHeadOfSeven();
        $this->tick();

        self::assertSame([0, $merged, null], [$pending, $acknowledged, $this->reviewLaneHeads()->queued('alpha', new ChangeId('7'))?->head]);
    }

    /**
     * @return list<array{string, string, HeadStatus, string}>
     */
    private function publishedStatuses(): array
    {
        return array_map(static fn (array $published): array => [$published['change'], $published['verdict']->head->hash, $published['verdict']->status, $published['verdict']->description], $this->forgeWrites->published);
    }

    // Counted, so a test sees how often a tick reads the title.
    private function publishedText(): ChangeText
    {
        ++$this->titleReads;

        return new ChangeText($this->title, $this->description);
    }

    // Each lookup goes to the stored rounds except one of a change the test made unreadable, because the decisions need one pull request's lookup to fail alone.
    private function roundLookups(): EntityManagerInterface
    {
        $repository = self::createStub(EntityRepository::class);
        $repository->method('count')->willReturnCallback(function (array $criteria): int {
            $change = $criteria['change'] ?? null;

            return is_string($change) && in_array($change, $this->unreadableRounds, true) ? throw new RuntimeException('The rounds of '.$change.' cannot be read.') : $this->entities->getRepository(StartedRound::class)->count(['project' => $criteria['project'] ?? null, 'change' => $change]);
        });
        $lookups = self::createStub(EntityManagerInterface::class);
        $lookups->method('getRepository')->willReturn($repository);

        return $lookups;
    }

    private function panel(): Panel
    {
        return new Panel([new PanelReviewer(new ReviewerRole('core', 'Review the change.'), new ReviewerModel(Tier::Strong, Provider::Anthropic), 10)], QuorumPolicy::All);
    }
}
