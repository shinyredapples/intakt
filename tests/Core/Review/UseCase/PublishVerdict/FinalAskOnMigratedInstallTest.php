<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\PublishVerdict;

use Closure;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Contract\BuildStepOutcome;
use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\CleanMainMerges;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\MainConflicts;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Git\Contract\PreparedMerge;
use Intakt\Core\Git\UseCase\DecideDependencyChange\DecideDependencyChange;
use Intakt\Core\Git\UseCase\DecideDependencyChange\RevisionFiles;
use Intakt\Core\Git\UseCase\ListProtectedChanges\ChangedPaths;
use Intakt\Core\Git\UseCase\ListProtectedChanges\ListProtectedChanges;
use Intakt\Core\Git\UseCase\ListProtectedChanges\ProtectedHeadsOfMirrors;
use Intakt\Core\Git\UseCase\ReadDecisionHead\DecisionHeadsOfMirrors;
use Intakt\Core\Lanes\Contract\PushedHeadSizing;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\BuildHolds;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlot;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlotHandler;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Merge\UseCase\Land\DependencyDecisionOpen;
use Intakt\Core\Merge\UseCase\Land\Land;
use Intakt\Core\Platform\Contract\Redaction;
use Intakt\Core\Review\Contract\ApprovalProof;
use Intakt\Core\Review\Contract\AskAboutVerdict;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\Panel;
use Intakt\Core\Review\Contract\PanelReviewer;
use Intakt\Core\Review\Contract\PromptCut;
use Intakt\Core\Review\Contract\ProtectedClass;
use Intakt\Core\Review\Contract\PublicationHolds;
use Intakt\Core\Review\Contract\PublishHandedOverChange;
use Intakt\Core\Review\Contract\QueuedRound;
use Intakt\Core\Review\Contract\QuorumPolicy;
use Intakt\Core\Review\Contract\ReviewBrief;
use Intakt\Core\Review\Contract\ReviewerRole;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\StartReviewAtHead;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictIdentity;
use Intakt\Core\Review\Contract\VerdictNeed;
use Intakt\Core\Review\Contract\VerdictUnreadable;
use Intakt\Core\Review\Domain\OwnerWaitLines;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\ReviewSubject;
use Intakt\Core\Review\Domain\ReviewTarget;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\UseCase\DecideRound\KeptDecisions;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\EscalatedHeads;
use Intakt\Core\Review\UseCase\HandBudgetHeadToLanding\HandBudgetHeadToLanding;
use Intakt\Core\Review\UseCase\LimitOwnerWaits\BuildsBeforeTheOwner;
use Intakt\Core\Review\UseCase\LimitOwnerWaits\OwnerPlaces;
use Intakt\Core\Review\UseCase\LimitOwnerWaits\PushesBeforeTheOwner;
use Intakt\Core\Review\UseCase\PublishVerdict\AskAboutVerdictHandler;
use Intakt\Core\Review\UseCase\PublishVerdict\EarlyOwnerAsks;
use Intakt\Core\Review\UseCase\PublishVerdict\FinalAskReadiness;
use Intakt\Core\Review\UseCase\PublishVerdict\LaterRounds;
use Intakt\Core\Review\UseCase\PublishVerdict\OwedVerdictRequests;
use Intakt\Core\Review\UseCase\PublishVerdict\OwnerAsks;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishVerdict;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishVerdictHandler;
use Intakt\Core\Review\UseCase\PublishVerdict\RecoverVerdictPublication;
use Intakt\Core\Review\UseCase\PublishVerdict\VerdictsBehindRequests;
use Intakt\Core\Review\UseCase\RunReviewRound\EndedReviews;
use Intakt\Core\Review\UseCase\RunReviewRound\KeptReviews;
use Intakt\Core\Review\UseCase\RunReviewRound\PreparedReview;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use Intakt\Core\Review\UseCase\RunReviewRound\RunReviewRound;
use Intakt\Core\Review\UseCase\RunReviewRound\SettledHeads;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Contract\OwnerAnswers;
use Intakt\Core\Watcher\Contract\ProtectedAskState;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Core\Watcher\Domain\CleanMerges;
use Intakt\Core\Watcher\Domain\HeadAsks;
use Intakt\Core\Watcher\Domain\SeenChange;
use Intakt\Core\Watcher\Domain\ShownContent;
use Intakt\Core\Watcher\Domain\StartedRound;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\FindChangedPullRequests;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\SeenListings;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\BootGate;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\HeadGate;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\OwnerApprovedHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StaleVerdicts;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StartedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchPullRequests;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchPullRequestsHandler;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\HeadMove;
use Intakt\Plugin\Forge\Contract\HeadMoveKind;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OpenFindingsWrites;
use Intakt\Plugin\Forge\Contract\OwnerDecisionKind;
use Intakt\Plugin\Forge\Contract\OwnerHeadDecision;
use Intakt\Plugin\Forge\Contract\PublishedAnswers;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubPullRequestBranches;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubWatchReads;
use Intakt\Plugin\GitHubForge\UseCase\ApprovePush\PushApprovalCommand;
use Intakt\Plugin\GitHubForge\UseCase\ApprovePush\PushGate;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\GitHubWorkSource;
use Intakt\Plugin\HomeAssistantNotifier\Infrastructure\HomeAssistantNotifier;
use Intakt\Plugin\Language\Contract\Language;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\StartReviewAtHeadHandler;
use Intakt\Plugin\Notifier\Contract\Notice;
use Intakt\Plugin\Vendor\Contract\NoProviderLeft;
use Intakt\Plugin\Vendor\Contract\ProviderRejectedTheKey;
use Intakt\Plugin\WorkSource\Contract\NothingPicked;
use Intakt\Plugin\WorkSource\Contract\PassedOverTasks;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\WorkerState;
use Intakt\Plugin\WorkSource\Contract\WorkPick;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Intakt\Tests\Application\MigratedDatabase;
use Intakt\Tests\Core\Build\RecordedIssues;
use Intakt\Tests\Core\Git\UseCase\PushBranch\MergeScenario;
use Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot\QueuedBuilds;
use Intakt\Tests\Core\Lanes\UseCase\ReleaseBuildSlot\BuildOnASlot;
use Intakt\Tests\Core\Lanes\WithinTheSizeLimit;
use Intakt\Tests\Core\Merge\LandingRig;
use Intakt\Tests\Core\Review\SampleIdentity;
use Intakt\Tests\Core\Review\UseCase\LimitOwnerWaits\AfterFirstReadOf;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests\StandingQueryBus;
use Intakt\Tests\Plugin\GitHubForge\AppKey;
use Intakt\Tests\Plugin\GitHubForge\RecordedOwnerDecisions;
use Intakt\Tests\Plugin\GitHubForge\RecordedTrust;
use Intakt\Tests\Plugin\GitHubForge\ScriptedIssue;
use Intakt\Tests\Plugin\Notifier\ScriptedNotifier;
use Intakt\Tests\Support\CompiledContainers;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\PinnableClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\ResponseInterface;

// On the tables the migrations build, with the container's watcher, publisher and GitHub adapters over recorded answers and the protected paths read from a real mirror, because tests of the single parts cannot prove that they meet on an install.
#[Group('persistence')]
#[CoversClass(OwnerAsks::class)]
#[CoversClass(EarlyOwnerAsks::class)]
#[CoversClass(AskAboutVerdictHandler::class)]
#[CoversClass(OwedVerdictRequests::class)]
#[CoversClass(VerdictsBehindRequests::class)]
#[CoversClass(DecisionHeadsOfMirrors::class)]
#[CoversClass(FinalAskReadiness::class)]
#[CoversClass(OwnerPlaces::class)]
#[CoversClass(PushesBeforeTheOwner::class)]
#[CoversClass(BuildsBeforeTheOwner::class)]
#[CoversClass(BuildHolds::class)]
#[CoversClass(FillBuildSlotHandler::class)]
#[CoversClass(PushApprovalCommand::class)]
#[CoversClass(PushGate::class)]
#[CoversClass(PublishVerdictHandler::class)]
#[CoversClass(RecoverVerdictPublication::class)]
#[CoversClass(WatchPullRequestsHandler::class)]
#[CoversClass(OwnerApprovedHeads::class)]
#[CoversClass(DependencyDecisionOpen::class)]
#[CoversClass(CleanMainMerges::class)]
#[CoversClass(CleanMerges::class)]
#[CoversClass(ShownContent::class)]
#[CoversClass(HeadAsks::class)]
#[CoversClass(KeptReviews::class)]
#[CoversClass(SettledHeads::class)]
#[CoversClass(EscalatedHeads::class)]
#[CoversClass(PreparedReview::class)]
#[CoversClass(EndedReviews::class)]
#[CoversClass(KeptDecisions::class)]
final class FinalAskOnMigratedInstallTest extends KernelTestCase
{
    use BuildOnASlot;

    private const string PROJECTS = "projects:\n    alpha:\n        watch: { repository: /nowhere/widget, base: main, task: Review the pull request., github: acme/widget }\n    beta:\n        watch: { repository: /nowhere/gadget, base: main, task: Review the pull request., github: acme/gadget }\n";
    private const string START = '2026-11-25T10:00:00+00:00';
    private const string DEFERRED = 'pending: Intakt approves this head; the owner is asked once CI is green, no review is running and it merges with main.';
    private const string WAITS = 'pending: Intakt approves this head; it touches protected paths and waits for the owner.';
    private const string QUEUED = 'pending: Intakt approves this head; the owner is asked about it once fewer heads wait for an answer.';
    private const string ANSWERED = 'pending: Intakt approves this head; it needs the owner, who has already answered.';
    private const string BOT_WAITS = 'pending: Intakt approves this head; a dependency bot opened it, so it waits for the owner.';
    // bin/check on no floor, because most tests change that path and must stay as they were.
    private const array PROTECTED_PATHS = ['bin/check', 'gates', '.github'];
    private const array FLOORS = ['approval_system' => ['gates'], 'permissions' => ['.github']];

    // How the watcher is told a later head moved, because the project names no work tree to read it from.
    private HeadMoveKind $move = HeadMoveKind::Unmoved;

    /** @var array<mixed> */
    private array $savedServer = [];

    /** @var array<mixed> */
    private array $savedEnv = [];

    private CompiledContainers $containers;

    private string $install = '';

    private MergeScenario $scenario;

    private RoundFixture $fixture;

    private PinnableClock $clock;

    private RecordedHandedOverPull $pull;

    private ?ScriptedIssue $heldTask = null;

    private string $head = '';

    private int $judged = 0;

    // Another name only in the test of two reviewers that share one, because two rules of a panel can give both the same role.
    /** @var non-empty-string */
    private string $secondRole = 'role-2';

    public function testAProtectedHeadIsAskedAboutOnItsFirstPassAndHoldsNoBuildSlotWhileItWaits(): void
    {
        $slots = self::getContainer()->get(BuildSlots::class);
        $builds = new QueuedBuilds($this->entities()->getConnection());
        $build = $this->claimTheSlot($builds);
        $slot = static fn (): string => null === $slots->holding('alpha', 7) && $slots->isFree(1) ? 'slot free' : 'slot held';
        $steps = ['building' => [$slot(), ...$this->shown()]];
        $this->endTheBuild($build, $builds);

        $this->openPullOf('bin/check');
        $this->pull->ciConclusion = null;
        $this->reviewed(self::neutral());
        $this->passAt('+0 minutes');
        $steps['approved, CI running'] = [$slot(), ...$this->shown()];
        $this->pull->ciConclusion = 'success';
        $this->pull->mergeable = false;
        $this->passAt('+5 minutes');
        $steps['CI green, conflict with main'] = [$slot(), ...$this->shown()];
        $this->pull->mergeable = true;
        $this->passAt('+10 minutes');
        $steps['ready'] = [$slot(), ...$this->shown()];
        $this->passAt('+15 minutes');
        $this->passAt('+7 days');
        $steps['a week later'] = [$slot(), ...$this->shown()];

        self::assertSame([
            'building' => ['slot held', 0, []],
            'approved, CI running' => ['slot free', 1, ['owner_asked protected_paths']],
            'CI green, conflict with main' => ['slot free', 1, ['owner_asked protected_paths']],
            'ready' => ['slot free', 1, ['owner_asked protected_paths']],
            'a week later' => ['slot free', 1, ['owner_asked protected_paths']],
        ], $steps);
        self::assertSame([self::WAITS], $this->statuses());
        self::assertSame(['status:waiting-on-you'], $this->pull->conversation->labels);
        self::assertStringContainsString('- <code>bin/check</code>', implode("\n", $this->pull->conversation->comments));
    }

    // On a head whose decisions were never read, because a question about a decision is asked whatever the cap and takes no place.
    public function testAtTheCapAReadyHeadIsQueuedInSilenceAndAskedOnceAPlaceFrees(): void
    {
        array_map($this->waitsInAnotherProject(...), [1, 2, 3]);
        $slots = self::getContainer()->get(BuildSlots::class);
        $slots->open(1);
        $this->openPullOf('bin/check');
        $this->pull->mainInHead = str_repeat('9', 40);
        $this->reviewed(self::neutral());
        $this->passAt('+0 minutes');
        $this->passAt('+10 minutes');
        $queued = [$this->shown()[0], $this->pull->conversation->labels, $this->statuses(), $slots->isFree(1), $this->placeLines()];

        $this->ownerAnswersInAnotherProject(2);
        $this->passAt('+20 minutes');
        $this->passAt('+7 days');

        self::assertSame([0, ['status:in-review'], [self::QUEUED], true, ['owner_wait_queued']], $queued);
        self::assertSame([1, ['status:waiting-on-you'], [self::QUEUED, self::WAITS]], [$this->shown()[0], $this->pull->conversation->labels, $this->statuses()]);
        self::assertSame(['owner_wait_queued', 'owner_place_taken'], $this->placeLines());
    }

    /**
     * @return iterable<string, array{Closure(self): string, string}>
     */
    public static function endsOfAHeldPush(): iterable
    {
        yield 'the owner approves the push' => [static fn (self $test): string => $test->ownerAnswersTheHeldPush('approve'), 'push: approved by the owner for %s'];
        yield 'the owner sends it back' => [static fn (self $test): string => $test->ownerAnswersTheHeldPush('changes'), 'push: held, the owner sent %s back on issue #7'];
        yield 'its task is closed and nobody looks at the push again' => [static function (self $test): string {
            $test->taskOfTheHeldPush()->state = 'closed';

            return '';
        }, ''];
    }

    // Through the command that asks about a push and the watcher that asks about a head, because only both on one ledger prove that they share the places.
    /**
     * @param Closure(self): string $end
     */
    #[DataProvider('endsOfAHeldPush')]
    public function testAHeldPushInTheLastPlaceQueuesAReadyHeadUntilItsWaitEnds(Closure $end, string $said): void
    {
        array_map($this->waitsInAnotherProject(...), [1, 2]);
        $slots = self::getContainer()->get(BuildSlots::class);
        $slots->open(1);
        $this->openPullOf('bin/check');
        $this->pull->mainInHead = str_repeat('9', 40);
        $held = $this->holdAPush();
        $asked = $this->lookAtTheHeldPush();
        $this->reviewed(self::neutral());
        $this->passAt('+0 minutes');
        $this->passAt('+10 minutes');
        $queued = [$this->shown()[0], $this->pull->conversation->labels, $this->statuses(), $slots->isFree(1), $this->placeAndPushLines()];

        $answer = $end($this);
        $this->passAt('+20 minutes');
        $this->passAt('+7 days');

        self::assertSame(['push: held, the owner was asked on issue #7 to approve '.$held, sprintf($said, $held)], [$asked, $answer]);
        self::assertSame([0, ['status:in-review'], [self::QUEUED], true, ['push_approval_asked', 'owner_wait_queued']], $queued);
        self::assertSame([1, ['status:waiting-on-you'], [self::QUEUED, self::WAITS]], [$this->shown()[0], $this->pull->conversation->labels, $this->statuses()]);
        self::assertSame(['push_approval_asked', 'owner_wait_queued', 'push_approval_ended', 'owner_place_taken'], $this->placeAndPushLines());
        self::assertCount(1, $this->taskOfTheHeldPush()->posted());
    }

    public function testAnEarlyQuestionGoesOutAtTheCapAndTakesNoPlace(): void
    {
        array_map($this->waitsInAnotherProject(...), [1, 2, 3]);
        $this->openPullOf('bin/check');
        $this->reviewed(self::neutral());

        $this->passAt('+0 minutes');

        self::assertSame([1, [self::WAITS], []], [$this->shown()[0], $this->statuses(), $this->placeLines()]);
    }

    // The request is the watcher's own early question, because a build must wait on what an install recorded and not on a line a test wrote.
    public function testABuildKnownToNeedTheOwnerWaitsAtTheCapWithOneNoticeAndLetsOtherWorkStart(): void
    {
        $notifier = $this->offering($this->freshTask(7), $this->freshTask(8), $this->freshTask(9));
        array_map($this->waitsInAnotherProject(...), [1, 2, 3]);
        $this->openPullOf('bin/check');
        $this->pull->ciConclusion = null;
        $this->openedByABuildOf(7, RecordedHandedOverPull::ADDRESS);
        $this->passAt('+0 minutes');
        $asked = $this->shown()[0];

        $held = [];
        foreach ([8, 9, 7] as $ended) {
            $this->fillTheSlot();
            $held[] = $this->tasksOnTheSlot(7, 8, 9);
            self::getContainer()->get(BuildSlots::class)->release(1, 'alpha', $ended);
        }

        self::assertSame([1, [[8], [9], []]], [$asked, $held]);
        self::assertSame(['The build of task #7 of alpha waits: it needs your decision, and your queue is full. It can start once a place frees.'], array_map(static fn (Notice $notice): string => $notice->message, $notifier->pushed));
        self::assertSame(['notice_sending', 'notice_delivered'], $this->placeAndNoticeLines());
    }

    // A ready head queued beside the build, because a place that frees is the queued head's before it is the build's, and only the build is worth a notice.
    public function testADeferredBuildStartsOnceAPlaceIsLeftAfterTheQueuedHeadTookTheFirstOne(): void
    {
        $this->offering($this->freshTask(7));
        array_map($this->waitsInAnotherProject(...), [1, 2, 3]);
        $this->openPullOf('bin/check');
        $this->pull->mainInHead = str_repeat('9', 40);
        $this->reviewed(self::neutral());
        $this->passAt('+0 minutes');
        $this->needsTheOwner(7, 'https://github.com/acme/widget/pull/3');
        $look = fn (): array => [$this->shown()[0], $this->tasksOnTheSlot(7), $this->placeAndNoticeLines()];

        $this->fillTheSlot();
        $this->fillTheSlot();
        $steps = ['at the cap' => $look()];
        $this->ownerAnswersInAnotherProject(2);
        $this->fillTheSlot();
        $steps['a place freed'] = $look();
        $this->passAt('+20 minutes');
        $this->fillTheSlot();
        $steps['the queued head asked'] = $look();
        $this->ownerAnswersInAnotherProject(3);
        $this->fillTheSlot();
        $steps['another place freed'] = $look();

        $waiting = ['owner_wait_queued', 'notice_sending', 'notice_delivered'];
        self::assertSame([
            'at the cap' => [0, [], $waiting],
            'a place freed' => [0, [], $waiting],
            'the queued head asked' => [1, [], [...$waiting, 'owner_place_taken']],
            'another place freed' => [1, [7], [...$waiting, 'owner_place_taken']],
        ], $steps);
    }

    public function testATasksOwnReworkStartsAtTheCapWithoutANotice(): void
    {
        $notifier = $this->offering(new Task(7, 'Task 7', 3, 'feat/7'));
        array_map($this->waitsInAnotherProject(...), [1, 2, 3]);
        $this->needsTheOwner(7, 'https://github.com/acme/widget/pull/3');

        $this->fillTheSlot();

        self::assertSame([[7], []], [$this->tasksOnTheSlot(7), $notifier->pushed]);
    }

    /**
     * @return iterable<string, array{Closure(RecordedHandedOverPull): void, list<string>}>
     */
    public static function failedRequests(): iterable
    {
        yield 'refused, so the place goes back' => [static function (RecordedHandedOverPull $pull): void { $pull->takesComments = false; }, ['owner_place_taken', 'owner_place_returned']];
        yield 'stored without an answer, so the owner reads it and the place stays' => [static function (RecordedHandedOverPull $pull): void { $pull->answersComments = false; }, ['owner_place_taken']];
    }

    /**
     * @param Closure(RecordedHandedOverPull): void $fail
     * @param list<string>                          $places
     */
    #[DataProvider('failedRequests')]
    public function testAFailedRequestGivesItsPlaceBackUnlessItWasPosted(Closure $fail, array $places): void
    {
        $this->openPullOf('bin/check');
        $this->pull->mainInHead = str_repeat('9', 40);
        $this->pull->ciConclusion = null;
        $this->reviewed(self::neutral());
        $this->passAt('+0 minutes');
        $this->pull->ciConclusion = 'success';
        $fail($this->pull);

        $this->failsToDeliver(fn () => $this->passAt('+10 minutes'));
        $failed = $this->placeLines();
        [$this->pull->takesComments, $this->pull->answersComments] = [true, true];
        $this->passAt('+30 minutes');

        self::assertSame([$places, 1, 'owner_place_taken'], [$failed, $this->shown()[0], array_last($this->placeLines())]);
    }

    // Delivered twice, because Messenger hands a message out again when its worker stopped before it acknowledged it.
    public function testAPublicationDeliveredAgainAsksNoSecondTime(): void
    {
        $this->openPullOf('bin/check');
        $roundId = $this->reviewed(self::neutral());
        $this->passAt('+0 minutes');
        $before = $this->shown();

        $this->deliver(new PublishVerdict($roundId));

        self::assertSame([[1, ['owner_asked protected_paths']], $before], [$before, $this->shown()]);
    }

    public function testAnApprovalTheOwnerWithdrawsMakesTheHeadWaitAgainWithoutASecondRequest(): void
    {
        $this->openPullOf('bin/check');
        $this->reviewed(self::neutral());
        $this->passAt('+0 minutes');
        $this->pull->owner->reviewed('APPROVED', '2026-11-25T10:04:00Z');
        $this->passAt('+10 minutes');
        $approved = $this->pull->conversation->labels;

        // The same review, because GitHub keeps a dismissed one in place and only changes its state.
        $this->pull->owner->reviews = [];
        $this->pull->owner->reviewed('DISMISSED', '2026-11-25T10:04:00Z');
        $this->passAt('+20 minutes');
        $withdrawn = $this->pull->conversation->labels;
        $this->reviewed(self::neutral());
        $this->passAt('+30 minutes');
        $this->passAt('+7 days');

        self::assertSame([['status:in-review'], ['status:waiting-on-you'], ['status:waiting-on-you']], [$approved, $withdrawn, $this->pull->conversation->labels]);
        self::assertSame([1, ['owner_asked protected_paths', 'owner_approved_head', 'owner_approvals_voided']], $this->shown());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function headsOfADependencyBot(): iterable
    {
        yield 'without protected paths' => ['composer.lock', 'dependency_bot', self::BOT_WAITS];
        yield 'with a protected path' => ['bin/check', 'protected_paths', self::WAITS];
    }

    // Handed over by the line alone, because a dependency bot's pull request is not taken in yet (T97) and only its request at the end is built.
    #[DataProvider('headsOfADependencyBot')]
    public function testADependencyBotsHeadIsAskedAboutOnceAtTheEndWhateverItTouches(string $path, string $cause, string $waits): void
    {
        $this->openPullOf($path);
        $this->pull->author = RecordedTrust::FOREIGN_BOT;
        new WatcherLedger($this->fixture->ledger())->changeHandedToIntakt('alpha', $this->listed());
        $this->pull->mergeable = false;
        $this->reviewed(self::neutral());
        $this->passAt('+0 minutes');
        $before = $this->shown();
        $this->pull->mergeable = true;
        $this->passAt('+5 minutes');
        $this->passAt('+7 days');

        self::assertSame([[0, []], [1, ['owner_asked '.$cause]]], [$before, $this->shown()]);
        self::assertSame([self::DEFERRED, $waits], $this->statuses());
    }

    public function testAnUntrustedPackageIsAskedAboutOnTheFirstHeadWhileCiIsRedAndAgainOnlyWhenItChanges(): void
    {
        $this->openPullOf('composer.json', '{"require": {"acme/tool": "^1.0"}}');
        $this->push('composer.lock', self::lockFrom('https://example.invalid/a.zip'));
        $this->pull->ciConclusion = 'failure';
        $this->passAt('+0 minutes');
        $heads = ['first' => [$this->shown()[0], $this->answerAtTheHead()]];
        $asked = implode("\n", $this->pull->conversation->comments);
        $this->pull->owner->reviewed('APPROVED', '2026-11-25T10:04:00Z', ['commit_id' => $this->head]);
        $this->passAt('+10 minutes');
        $heads['approved'] = [$this->shown()[0], $this->answerAtTheHead()];
        $this->push('src/Thing.php', "reworked\n");
        $this->passAt('+20 minutes');
        $heads['unchanged rework'] = [$this->shown()[0], $this->answerAtTheHead()];
        $this->push('composer.lock', self::lockFrom('https://example.invalid/b.zip'));
        $this->passAt('+30 minutes');
        $heads['another artifact'] = [$this->shown()[0], $this->answerAtTheHead()];

        self::assertSame([
            'first' => [1, ProtectedAskState::Open],
            'approved' => [1, ProtectedAskState::Approved],
            'unchanged rework' => [1, ProtectedAskState::Approved],
            'another artifact' => [2, ProtectedAskState::Open],
        ], $heads);
        self::assertStringContainsString('<code>acme/tool</code>: is not from a trusted vendor', $asked);
        self::assertSame([], $this->statuses());
    }

    public function testAChangedProtectedDiffIsAskedAboutAgainAndAnUnchangedOneIsNot(): void
    {
        $this->openPullOf('bin/check');
        $this->pull->mergeable = false;
        $this->passAt('+0 minutes');
        [$asked, $first] = [[$this->shown()[0]], $this->head];
        $line = array_first(iterator_to_array($this->fixture->ledger()->readOfKinds(LedgerEventKind::OwnerAsked), false)) ?? self::fail('The first pass asks the owner.');
        $this->push('src/Thing.php', "reworked\n");
        $this->passAt('+10 minutes');
        $asked[] = $this->shown()[0];
        // Read from the comment as Intakt really words it, because a question whose ledger line failed is recorded later with the head it names.
        $named = self::getContainer()->get(PublishedAnswers::class)->headAskedAbout(new ChangeId(RecordedHandedOverPull::ADDRESS), (string) PayloadFields::of($line)->text('decision'));
        $this->push('bin/check', "changed again\n");
        $this->passAt('+20 minutes');
        $asked[] = $this->shown()[0];

        self::assertSame([[1, 1, 2], $first], [$asked, $named?->hash]);
    }

    /**
     * @return iterable<string, array{string, string, Closure(RecordedOwnerDecisions, string): void}>
     */
    public static function lateApprovals(): iterable
    {
        $untrusted = '{"require": {"acme/tool": "^1.0"}}';
        $review = self::reviewAt('2026-11-25T10:08:00Z', 'APPROVED');
        $comment = self::approveCommentAt('2026-11-25T10:08:00Z');

        yield 'a dependency change, by review' => ['composer.json', $untrusted, $review];
        yield 'a dependency change, by comment' => ['composer.json', $untrusted, $comment];
        yield 'a protected diff, by review' => ['bin/check', "changed\n", $review];
        yield 'a protected diff, by comment' => ['bin/check', "changed\n", $comment];
    }

    // Answered before the rework's first pass, because that pass learns only halfway that the rework keeps the decision and must still read the answer.
    /**
     * @param Closure(RecordedOwnerDecisions, string): void $approve
     */
    #[DataProvider('lateApprovals')]
    public function testAnApprovalOfTheAskedHeadGivenAfterTheBranchMovedOnCoversTheReworkInItsFirstPass(string $path, string $content, Closure $approve): void
    {
        $this->openPullOf($path, $content);
        $this->pull->mergeable = false;
        $this->passAt('+0 minutes');
        $asked = $this->head;
        $this->push('src/Thing.php', "reworked\n");
        $approve($this->pull->owner, $asked);

        $this->passAt('+10 minutes');
        $first = $this->answerAtTheHead();
        $this->passAt('+20 minutes');

        self::assertSame([ProtectedAskState::Approved, ProtectedAskState::Approved], [$first, $this->answerAtTheHead()]);
        self::assertSame([1, ['owner_asked first', 'owner_approved_head first']], [$this->shown()[0], $this->ownerLines(['first' => $asked, 'rework' => $this->head])]);
    }

    /**
     * @return iterable<string, array{string, Closure(RecordedOwnerDecisions, string): void, Closure(RecordedOwnerDecisions, string): void}>
     */
    public static function withdrawalsOnEarlierHeads(): iterable
    {
        $at = '2026-11-25T10:24:00Z';

        yield 'the review of the asked head dismissed' => ['first', self::reviewAt($at, 'APPROVED'), self::reviewAt($at, 'DISMISSED')];
        yield 'the comment on the asked head deleted' => ['first', self::approveCommentAt($at), self::deletedComments()];
        yield 'the review of a rework dismissed' => ['rework', self::reviewAt($at, 'APPROVED'), self::reviewAt($at, 'DISMISSED')];
        yield 'the comment on a rework deleted' => ['rework', self::approveCommentAt($at), self::deletedComments()];
    }

    /**
     * @param Closure(RecordedOwnerDecisions, string): void $approve
     * @param Closure(RecordedOwnerDecisions, string): void $withdraw
     */
    #[DataProvider('withdrawalsOnEarlierHeads')]
    public function testAnApprovalWithdrawnOnAnEarlierHeadMakesTheLaterHeadWaitAgainWithoutASecondRequest(string $on, Closure $approve, Closure $withdraw): void
    {
        $this->openPullOf('bin/check');
        $this->pull->mergeable = false;
        $this->passAt('+0 minutes');
        $heads = ['first' => $this->head];
        $this->push('src/Thing.php', "reworked\n");
        $this->passAt('+10 minutes');
        $heads['rework'] = $this->head;
        $this->push('src/Other.php', "again\n");
        $this->passAt('+20 minutes');
        $heads['latest'] = $this->head;
        $answers = [$this->answerAtTheHead()];
        $approve($this->pull->owner, $heads[$on]);
        $this->passAt('+30 minutes');
        $answers[] = $this->answerAtTheHead();
        $withdraw($this->pull->owner, $heads[$on]);
        $this->passAt('+40 minutes');
        $answers[] = $this->answerAtTheHead();
        $this->passAt('+7 days');
        $answers[] = $this->answerAtTheHead();

        self::assertSame([ProtectedAskState::Open, ProtectedAskState::Approved, ProtectedAskState::Open, ProtectedAskState::Open], $answers);
        self::assertSame([1, ['owner_asked first', 'owner_approved_head '.$on, 'owner_approvals_voided '.$on]], [$this->shown()[0], $this->ownerLines($heads)]);
    }

    /**
     * @return iterable<string, array{array{string, string}, Closure(RecordedOwnerDecisions, string): void, Closure(RecordedOwnerDecisions, string): void}>
     */
    public static function withdrawalsOfACarriedApproval(): iterable
    {
        $at = '2026-11-25T10:04:00Z';
        $dependency = ['composer.json', '{"require": {"acme/tool": "^1.0"}}'];
        $protected = ['bin/check', "changed\n"];

        yield 'a dependency change, the review dismissed' => [$dependency, self::reviewAt($at, 'APPROVED'), self::reviewAt($at, 'DISMISSED')];
        yield 'a dependency change, the comment deleted' => [$dependency, self::approveCommentAt($at), self::deletedComments()];
        yield 'a protected diff, the review dismissed' => [$protected, self::reviewAt($at, 'APPROVED'), self::reviewAt($at, 'DISMISSED')];
        yield 'a protected diff, the comment deleted' => [$protected, self::approveCommentAt($at), self::deletedComments()];
    }

    // Recorded while its head was still the listed one, because the ledger then holds an approval no pass reads again unless it looks back at that head.
    /**
     * @param array{string, string}                         $change
     * @param Closure(RecordedOwnerDecisions, string): void $approve
     * @param Closure(RecordedOwnerDecisions, string): void $withdraw
     */
    #[DataProvider('withdrawalsOfACarriedApproval')]
    public function testAnApprovalCarriedToAReworkEndsWhenItIsWithdrawnOnItsOwnHead(array $change, Closure $approve, Closure $withdraw): void
    {
        $this->openPullOf(...$change);
        $this->pull->ciConclusion = 'failure';
        $this->passAt('+0 minutes');
        $heads = ['first' => $this->head];
        $approve($this->pull->owner, $heads['first']);
        $this->passAt('+10 minutes');
        $answers = ['approved' => $this->answerAtTheHead()];
        $this->push('src/Thing.php', "reworked\n");
        $this->passAt('+20 minutes');
        $heads['rework'] = $this->head;
        $answers['rework'] = $this->answerAtTheHead();
        $withdraw($this->pull->owner, $heads['first']);
        $this->passAt('+30 minutes');
        $answers['withdrawn'] = $this->answerAtTheHead();
        $this->passAt('+7 days');
        $answers['a week later'] = $this->answerAtTheHead();

        self::assertSame([
            'approved' => ProtectedAskState::Approved,
            'rework' => ProtectedAskState::Approved,
            'withdrawn' => ProtectedAskState::Open,
            'a week later' => ProtectedAskState::Open,
        ], $answers);
        self::assertSame([1, ['owner_asked first', 'owner_approved_head first', 'owner_approvals_voided first']], [$this->shown()[0], $this->ownerLines($heads)]);
    }

    public function testALateSendBackOfAnEarlierHeadEndsItsApprovalAndLeavesTheLaterHeadWaiting(): void
    {
        $this->openPullOf('bin/check');
        $this->pull->mergeable = false;
        $this->passAt('+0 minutes');
        $heads = ['first' => $this->head];
        $this->pull->owner->reviewed('APPROVED', '2026-11-25T10:04:00Z', ['commit_id' => $this->head]);
        $this->passAt('+10 minutes');
        $this->push('src/Thing.php', "reworked\n");
        $this->passAt('+20 minutes');
        $answers = [$this->answerAtTheHead()];
        $this->pull->owner->commented(RecordedOwnerDecisions::OWNER, 'changes '.$heads['first'].' Stop.', '2026-11-25T10:24:00Z');
        $this->passAt('+30 minutes');
        $answers[] = $this->answerAtTheHead();

        self::assertSame([ProtectedAskState::Approved, ProtectedAskState::Open], $answers);
        self::assertSame(['owner_asked first', 'owner_approved_head first', 'owner_sent_back_head first'], $this->ownerLines($heads));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function changesOfOnePartOfTheDependency(): iterable
    {
        yield 'only the source' => ['composer.lock', self::lockFrom('https://example.invalid/a.zip', 'https://example.invalid/fork.git')];
        yield 'only the locked artifact' => ['composer.lock', self::lockFrom('https://example.invalid/b.zip')];
        yield 'only a Composer setting' => ['composer.json', '{"require": {"acme/tool": "^1.0"}, "config": {"secure-http": false}}'];
    }

    #[DataProvider('changesOfOnePartOfTheDependency')]
    public function testALateApprovalCoversNoHeadThatChangesOnePartOfTheDependency(string $path, string $content): void
    {
        $this->openPullOf('composer.json', '{"require": {"acme/tool": "^1.0"}}');
        $this->push('composer.lock', self::lockFrom('https://example.invalid/a.zip'));
        $this->pull->ciConclusion = 'failure';
        $this->passAt('+0 minutes');
        $heads = ['first' => $this->head];
        $this->push($path, $content);
        $this->pull->owner->reviewed('APPROVED', '2026-11-25T10:08:00Z', ['commit_id' => $heads['first']]);
        $this->passAt('+10 minutes');
        $this->passAt('+20 minutes');
        $heads['changed'] = $this->head;

        self::assertSame([2, ProtectedAskState::Open], [$this->shown()[0], $this->answerAtTheHead()]);
        self::assertSame(['owner_asked first', 'owner_asked changed'], $this->ownerLines($heads));
    }

    public function testAnUnchangedReworkLandsOnTheApprovalOfTheFirstHeadWithOneRequest(): void
    {
        $rig = $this->landingOnTheRemote();
        $heads = $this->reworkCarryingAnApproval(self::reviewAt('2026-11-25T10:04:00Z', 'APPROVED'));
        $rig->hand('alpha', RecordedHandedOverPull::ADDRESS, $this->head);

        self::assertNull($rig->deliver(new Land('alpha', RecordedHandedOverPull::ADDRESS, $this->head, 1)));

        self::assertSame($heads['rework'], $this->scenario->tipOf('main'));
        self::assertSame([1, ['owner_asked first', 'owner_approved_head first']], [$this->shown()[0], $this->ownerLines($heads)]);
        self::assertSame($this->landingLines('landing_slot_taken alpha %s', 'landing_attempted alpha %s', 'head_landed alpha %s', 'landing_slot_released alpha %s merged'), $rig->lines());
    }

    /**
     * @return iterable<string, array{Closure(RecordedOwnerDecisions, string): void, Closure(RecordedOwnerDecisions, string): void, string}>
     */
    public static function newerAnswersOnTheFirstHead(): iterable
    {
        $at = '2026-11-25T10:04:00Z';
        $sendBack = static fn (RecordedOwnerDecisions $owner, string $head) => $owner->commented(RecordedOwnerDecisions::OWNER, 'changes '.$head.' Stop.', '2026-11-25T10:24:00Z');

        yield 'the review dismissed' => [self::reviewAt($at, 'APPROVED'), self::reviewAt($at, 'DISMISSED'), 'owner_approvals_voided first'];
        yield 'the comment deleted' => [self::approveCommentAt($at), self::deletedComments(), 'owner_approvals_voided first'];
        yield 'a send-back after it' => [self::reviewAt($at, 'APPROVED'), $sendBack, 'owner_sent_back_head first'];
    }

    // No pass after the owner's newer answer, because a landing between two passes is the one that could still trust the recorded approval.
    /**
     * @param Closure(RecordedOwnerDecisions, string): void $approve
     * @param Closure(RecordedOwnerDecisions, string): void $answer
     */
    #[DataProvider('newerAnswersOnTheFirstHead')]
    public function testANewerAnswerOnTheFirstHeadStopsTheLandingOfTheRework(Closure $approve, Closure $answer, string $recorded): void
    {
        $rig = $this->landingOnTheRemote();
        $heads = $this->reworkCarryingAnApproval($approve);
        $before = $this->scenario->tipOf('main');
        $answer($this->pull->owner, $heads['first']);
        $rig->hand('alpha', RecordedHandedOverPull::ADDRESS, $this->head);

        self::assertNull($rig->deliver(new Land('alpha', RecordedHandedOverPull::ADDRESS, $this->head, 1)));

        self::assertSame([$before, []], [$this->scenario->tipOf('main'), $rig->world->moved]);
        self::assertSame([1, ['owner_asked first', 'owner_approved_head first', $recorded]], [$this->shown()[0], $this->ownerLines($heads)]);
        self::assertSame($this->landingLines('landing_slot_taken alpha %s', 'landing_refused alpha %s dependency_change', 'landing_slot_released alpha %s no_longer_ready'), $rig->lines());
    }

    // While git prepares the merge, because the first look has passed by then and only the one right before the push can see the withdrawal.
    /**
     * @param Closure(RecordedOwnerDecisions, string): void $approve
     * @param Closure(RecordedOwnerDecisions, string): void $answer
     */
    #[DataProvider('newerAnswersOnTheFirstHead')]
    public function testANewerAnswerDuringThePreparationNeverLetsTheReworkReachMain(Closure $approve, Closure $answer, string $recorded): void
    {
        $rig = $this->landingOnTheRemote();
        $heads = $this->reworkCarryingAnApproval($approve);
        $before = $this->scenario->tipOf('main');
        $prepare = $rig->world->preparing;
        $rig->world->preparing = function (BranchMerge $merge) use ($prepare, $answer, $heads): PreparedMerge|MainConflicts {
            $answer($this->pull->owner, $heads['first']);

            return $prepare($merge);
        };
        $rig->hand('alpha', RecordedHandedOverPull::ADDRESS, $this->head);

        self::assertNull($rig->deliver(new Land('alpha', RecordedHandedOverPull::ADDRESS, $this->head, 1)));

        self::assertSame([$before, 1, []], [$this->scenario->tipOf('main'), count($rig->world->prepared), $rig->world->moved]);
        self::assertSame(['owner_asked first', 'owner_approved_head first', $recorded], $this->ownerLines($heads));
        self::assertSame($this->landingLines('landing_slot_taken alpha %s', 'landing_refused alpha %s dependency_change', 'landing_slot_released alpha %s no_longer_ready'), $rig->lines());
    }

    // Between two deliveries of one job, because the merge of main is published by then and only its green CI is still awaited.
    /**
     * @param Closure(RecordedOwnerDecisions, string): void $approve
     * @param Closure(RecordedOwnerDecisions, string): void $answer
     */
    #[DataProvider('newerAnswersOnTheFirstHead')]
    public function testANewerAnswerWhileCiRunsOnTheMergeNeverLetsItReachMain(Closure $approve, Closure $answer, string $recorded): void
    {
        $rig = $this->landingOnTheRemote();
        $heads = $this->reworkCarryingAnApproval($approve);
        $before = $this->scenario->commitOn('main', 'c.txt', "three\n");
        $rig->hand('alpha', RecordedHandedOverPull::ADDRESS, $this->head);
        $job = new Land('alpha', RecordedHandedOverPull::ADDRESS, $this->head, 1);
        self::assertNotNull($rig->deliver($job));
        $answer($this->pull->owner, $heads['first']);
        $rig->world->mergedCi = [CiRunState::Succeeded];

        self::assertNull($rig->deliver($job));

        self::assertSame([$before, 1, []], [$this->scenario->tipOf('main'), count($rig->world->published), $rig->world->moved]);
        self::assertSame(['owner_asked first', 'owner_approved_head first', $recorded], $this->ownerLines($heads));
        self::assertSame($this->landingLines('landing_slot_taken alpha %s', 'landing_merge_prepared alpha %s', 'landing_refused alpha %s dependency_change', 'landing_slot_released alpha %s no_longer_ready'), $rig->lines());
    }

    #[DataProvider('changesOfOnePartOfTheDependency')]
    public function testAReworkThatChangesOnePartOfTheDependencyAsksAgainAndDoesNotLandOnTheOldApproval(string $path, string $content): void
    {
        $rig = $this->landingOnTheRemote();
        $heads = $this->reworkCarryingAnApproval(self::reviewAt('2026-11-25T10:04:00Z', 'APPROVED'), [$path, $content]);
        $before = $this->scenario->tipOf('main');
        $rig->hand('alpha', RecordedHandedOverPull::ADDRESS, $this->head);

        self::assertNull($rig->deliver(new Land('alpha', RecordedHandedOverPull::ADDRESS, $this->head, 1)));

        self::assertSame([$before, []], [$this->scenario->tipOf('main'), $rig->world->moved]);
        self::assertSame([2, ['owner_asked first', 'owner_approved_head first', 'owner_asked rework']], [$this->shown()[0], $this->ownerLines($heads)]);
        self::assertSame($this->landingLines('landing_slot_taken alpha %s', 'landing_refused alpha %s dependency_change', 'landing_slot_released alpha %s no_longer_ready'), $rig->lines());
    }

    // Refused for its paths and not for its dependencies, because the carried approval settles only the dependency change.
    public function testAProtectedReworkStaysRefusedAlthoughItCarriesTheApprovalOfItsDependencyChange(): void
    {
        $rig = $this->landingOnTheRemote();
        $heads = $this->reworkCarryingAnApproval(self::reviewAt('2026-11-25T10:04:00Z', 'APPROVED'), ['bin/check', "changed\n"]);
        $before = $this->scenario->tipOf('main');
        $rig->hand('alpha', RecordedHandedOverPull::ADDRESS, $this->head);

        self::assertNull($rig->deliver(new Land('alpha', RecordedHandedOverPull::ADDRESS, $this->head, 1)));

        self::assertSame([$before, []], [$this->scenario->tipOf('main'), $rig->world->moved]);
        self::assertSame(['owner_asked first', 'owner_approved_head first', 'owner_asked rework'], $this->ownerLines($heads));
        self::assertSame($this->landingLines('landing_slot_taken alpha %s', 'landing_refused alpha %s protected_paths', 'landing_slot_released alpha %s no_longer_ready'), $rig->lines());
    }

    public function testASendBackAfterAnApprovalIsNotOverruledByThatApprovalOnALaterHead(): void
    {
        $this->openPullOf('bin/check');
        // Conflicting, so no pass starts a review of a head.
        $this->pull->mergeable = false;
        $this->passAt('+0 minutes');
        $this->pull->owner->reviewed('APPROVED', '2026-11-25T10:04:00Z', ['commit_id' => $this->head]);
        $this->passAt('+10 minutes');
        $this->push('src/Thing.php', "reworked\n");
        $this->passAt('+20 minutes');
        $answers = [$this->answerAtTheHead()];
        $this->pull->owner->reviewed('CHANGES_REQUESTED', '2026-11-25T10:24:00Z', ['commit_id' => $this->head, 'body' => 'Stop.']);
        $this->passAt('+30 minutes');
        $answers[] = $this->answerAtTheHead();
        $this->push('src/Other.php', "again\n");
        $this->passAt('+40 minutes');
        $answers[] = $this->answerAtTheHead();

        self::assertSame([ProtectedAskState::Approved, ProtectedAskState::SentBack, ProtectedAskState::Open], $answers);
        self::assertSame(1, $this->shown()[0]);
    }

    // With the protected paths and the dependency change, because the owner's approval of a head answers every decision it shows, so one named alone would let the other through unseen.
    public function testAReworkAfterASendBackIsPutToTheOwnerOnceItIsReadyWithEveryDecisionItShows(): void
    {
        $this->openPullOf('composer.json', '{"require": {"acme/tool": "^1.0"}}');
        $this->push('composer.lock', self::lockFrom('https://example.invalid/a.zip'));
        $this->push('bin/check', "changed\n");
        $this->pull->mergeable = false;
        $this->passAt('+0 minutes');
        $this->pull->owner->reviewed('CHANGES_REQUESTED', '2026-11-25T10:04:00Z', ['commit_id' => $this->head, 'body' => 'Stop.']);
        $this->passAt('+10 minutes');
        $this->push('src/Thing.php', "reworked\n");
        $this->reviewed(self::neutral());
        $this->passAt('+20 minutes');
        $asked = ['conflict with main' => [$this->shown()[0], $this->statuses()]];
        $this->pull->mergeable = true;
        $this->passAt('+30 minutes');
        $asked['ready'] = [$this->shown()[0], $this->statuses()];
        $this->passAt('+7 days');
        $asked['a week later'] = [$this->shown()[0], $this->statuses()];

        self::assertSame([
            'conflict with main' => [2, [self::DEFERRED]],
            'ready' => [3, [self::DEFERRED, self::WAITS]],
            'a week later' => [3, [self::DEFERRED, self::WAITS]],
        ], $asked);
        self::assertStringContainsString('(head '.$this->head.')', $this->lastAsk());
        self::assertStringContainsString("Protected paths:\n- <code>bin/check</code>", $this->lastAsk());
        self::assertStringContainsString('an approval of this head covers both', $this->lastAsk());
        self::assertStringContainsString("Found by the dependency policy:\n- <code>acme/tool</code>: is not from a trusted vendor", $this->lastAsk());
    }

    // Because the owner's approval settles the whole head, so nobody asks about the dependency change again.
    public function testTheRequestSaysBesideTheProtectedPathsThatTheDependencyChangeWasNotRead(): void
    {
        $this->openPullOf('bin/check');
        // A commit the mirror lacks, so the head's decisions stay unread.
        $this->pull->mainInHead = str_repeat('9', 40);
        $this->reviewed(self::neutral());

        $this->passAt('+0 minutes');

        self::assertStringContainsString('- <code>bin/check</code>', $this->lastAsk());
        self::assertStringContainsString('Intakt could not read whether this head also changes dependencies', $this->lastAsk());
    }

    // A head like this exists because a landing's merge and GitHub's own "Update branch" bring in a main the mirror was not told of yet.
    public function testAHeadThatHoldsANewerMainThanTheMirrorIsReadOnlyOnceTheMirrorCaughtUp(): void
    {
        $this->openPullOf('src/Thing.php');
        $this->pull->mergeable = false;
        $this->pull->mainInHead = $this->scenario->commitOn('main', 'bin/check', "changed on main\n");
        $this->head = $this->scenario->mergeMainOn('intakt/task');
        $this->scenario->fetchIntoTheMirror('intakt/task');
        $this->pull->pushed($this->head);
        $listed = new ListedHead('alpha', RecordedHandedOverPull::ADDRESS, $this->head);
        $heads = new WatchedHeads($this->fixture->ledger());
        $this->passAt('+0 minutes');
        $behind = [$this->shown(), $heads->ownerDecisionsReadAt($listed)];
        $this->scenario->updateMainInTheMirror();
        $this->passAt('+10 minutes');

        self::assertSame([[[0, []], null], [[0, []], []]], [$behind, [$this->shown(), $heads->ownerDecisionsReadAt($listed)]]);
    }

    public function testAnEarlyApprovalWithdrawnAfterTheStatusSaysAnsweredMakesTheStatusWaitAgain(): void
    {
        $this->openPullOf('bin/check');
        $this->pull->mergeable = false;
        $this->passAt('+0 minutes');
        $this->pull->owner->reviewed('APPROVED', '2026-11-25T10:04:00Z');
        $this->passAt('+10 minutes');
        $this->reviewed(self::neutral());
        $this->passAt('+15 minutes');
        $answered = $this->statuses();
        $this->pull->owner->reviews = [];
        $this->pull->owner->reviewed('DISMISSED', '2026-11-25T10:04:00Z');
        $this->passAt('+25 minutes');
        $this->passAt('+35 minutes');
        $this->passAt('+7 days');

        self::assertSame([[self::ANSWERED], [self::ANSWERED, self::WAITS]], [$answered, $this->statuses()]);
        self::assertSame(1, $this->shown()[0]);
    }

    public function testAnOrdinaryHeadNeverWaitsForTheOwner(): void
    {
        $this->openPullOf('src/Thing.php');
        $this->pull->mergeable = false;
        $this->reviewed(self::neutral());

        $this->passAt('+0 minutes');
        $conflicting = [$this->shown(), $this->statuses()];
        $this->pull->mergeable = true;
        $this->passAt('+5 minutes');
        $this->passAt('+7 days');

        $approvedAtOnce = [[0, []], ['success: Intakt approves this head.']];
        self::assertSame([$approvedAtOnce, $approvedAtOnce], [$conflicting, [$this->shown(), $this->statuses()]]);
    }

    /**
     * @return iterable<string, array{QuorumPolicy, array{int, list<string>}, string}>
     */
    public static function reviewsWithAMissingVendor(): iterable
    {
        yield 'the quorum is met without it' => [QuorumPolicy::Majority, [1, ['owner_asked protected_paths']], self::WAITS];
        yield 'no quorum without it' => [QuorumPolicy::All, [1, ['owner_asked protected_paths']], 'error: Intakt could not review this head.'];
    }

    /**
     * @param array{int, list<string>} $asked
     */
    #[DataProvider('reviewsWithAMissingVendor')]
    public function testAMissingReviewerVendorLeavesTheDecisionToTheOwnerForGood(QuorumPolicy $quorum, array $asked, string $status): void
    {
        $this->openPullOf('bin/check');
        $this->reviewed(new VerdictPerRole(
            otherwise: self::judged(ProtectedClass::Neutral),
            failures: ['Look at part 3.' => new ProviderRejectedTheKey(new RuntimeException('401'))],
        ), $quorum);

        $this->passAt('+0 minutes');
        $soon = $this->shown();
        $this->passAt('+30 days');

        self::assertSame([$asked, $asked, [$status]], [$soon, $this->shown(), array_values(array_unique($this->statuses()))]);
    }

    public function testALooseningClassIsAskedAboutAsItsVerdictArrivesAboutTheHeadItJudged(): void
    {
        $this->openPullOf('bin/check');
        $this->pull->ciConclusion = null;
        $this->passAt('+0 minutes');
        [$roundId, $reviewers] = $this->started();

        $this->arrives($reviewers[0], self::loosening());

        self::assertSame([2, ['owner_asked protected_paths', 'owner_asked protected_paths']], $this->shown());
        self::assertSame([['loosening_class', 'role-1', $this->head, $roundId]], $this->verdictRequests());
        self::assertStringContainsString('(head '.$this->head.')', $this->lastAsk());
        self::assertStringContainsString('A code reviewer (<code>role-1</code>) classed the protected part of this head as loosening.', $this->lastAsk());
        self::assertStringContainsString("Their reason, quoted:\n> ` It drops a check. `", $this->lastAsk());
        self::assertStringContainsString("Protected paths:\n- <code>bin/check</code>", $this->lastAsk());
        self::assertSame([ProtectedAskState::Open, []], [$this->answerAtTheHead(), $this->statuses()]);

        $this->arrives($reviewers[1], self::neutral());
        $this->judge(self::neutral());
        $this->pull->ciConclusion = 'success';
        $this->passAt('+10 minutes');
        $this->passAt('+7 days');

        self::assertSame([2, ['owner_asked protected_paths', 'owner_asked protected_paths']], $this->shown());
        self::assertSame([self::WAITS], $this->statuses());
    }

    // Delivered twice and said by both reviewers, because Messenger repeats a message and two reviewers often agree.
    public function testAHeadIsAskedAboutOnceHoweverManyVerdictsShowTheNeed(): void
    {
        $this->openPullOf('bin/check');
        $this->pull->ciConclusion = null;
        $this->passAt('+0 minutes');
        [$roundId, $reviewers] = $this->started();

        $this->arrives($reviewers[0], self::loosening());
        $this->arrives($reviewers[1], self::loosening());
        $this->deliver(new AskAboutVerdict($roundId, new CommitId($this->head), VerdictNeed::LooseningClass, 'role-1'));

        self::assertSame(2, $this->shown()[0]);
        self::assertCount(1, $this->verdictRequests());
    }

    /**
     * @return iterable<string, array{?ProtectedClass, list<string>}>
     */
    public static function classesGivenOnAProtectedHead(): iterable
    {
        yield 'loosens' => [ProtectedClass::Loosens, ['loosening_class']];
        yield 'none, which counts as loosening' => [null, ['missing_class']];
        yield 'neutral' => [ProtectedClass::Neutral, []];
        yield 'tightens' => [ProtectedClass::Tightens, []];
    }

    /**
     * @param list<string> $needs
     */
    #[DataProvider('classesGivenOnAProtectedHead')]
    public function testOnlyALooseningOrAMissingClassOfAProtectedHeadIsAskedAbout(?ProtectedClass $class, array $needs): void
    {
        $this->openPullOf('bin/check');
        $this->pull->ciConclusion = null;
        $this->passAt('+0 minutes');
        [, $reviewers] = $this->started();

        $this->arrives($reviewers[0], new VerdictPerRole(otherwise: self::judged($class)));

        self::assertSame($needs, array_column($this->verdictRequests(), 0));
    }

    public function testAVerdictOnAHeadWithoutProtectedPathsAsksNothing(): void
    {
        $this->openPullOf('src/Thing.php');
        $this->pull->ciConclusion = null;
        $this->passAt('+0 minutes');
        [, $reviewers] = $this->started();

        $this->arrives($reviewers[0], self::loosening());

        self::assertSame([0, []], $this->shown());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function approvedPaths(): iterable
    {
        yield 'a protected diff' => ['bin/check'];
        yield 'a floor' => ['gates/rule'];
    }

    #[DataProvider('approvedPaths')]
    public function testAClassCarriesToNoReworkWhileTheApprovalOfTheProtectedDiffDoes(string $path): void
    {
        $this->openPullOf($path);
        $this->pull->ciConclusion = null;
        $this->passAt('+0 minutes');
        [, $reviewers] = $this->started();
        $this->arrives($reviewers[0], self::loosening());
        $first = $this->head;
        $this->pull->owner->reviewed('APPROVED', '2026-11-25T10:04:00Z', ['commit_id' => $first]);
        $this->passAt('+10 minutes');
        $this->push('src/Thing.php', "reworked\n");
        $this->passAt('+20 minutes');
        [, $reworked] = $this->started();
        $this->arrives($reworked[0], self::neutral());
        $neutral = [$this->answerAtTheHead(), count($this->verdictRequests())];
        $this->push('src/Other.php', "again\n");
        $this->passAt('+30 minutes');
        [$roundId, $again] = $this->started();

        $this->arrives($again[0], self::loosening());

        self::assertSame([ProtectedAskState::Approved, 1], $neutral);
        self::assertSame(ProtectedAskState::Open, $this->answerAtTheHead());
        self::assertSame(['loosening_class', 'role-1', $this->head, $roundId], $this->verdictRequests()[1]);
        self::assertStringContainsString('(head '.$this->head.')', $this->lastAsk());
    }

    // Each reviewer is told the protected path again, because one that is not would give no class, which counts as loosening and would ask anew.
    public function testAReworkThatLeavesTheProtectedDiffAloneAndIsClassedNeutralAgainKeepsTheCarriedApproval(): void
    {
        $this->openPullOf('bin/check');
        $this->pull->ciConclusion = null;
        $this->passAt('+0 minutes');
        [, $reviewers] = $this->started();
        $this->arrives($reviewers[0], self::neutral());
        $this->pull->owner->reviewed('APPROVED', '2026-11-25T10:04:00Z', ['commit_id' => $this->head]);
        $this->passAt('+10 minutes');
        $this->push('src/Thing.php', "reworked\n");
        $this->passAt('+20 minutes');
        [, $reworked] = $this->started();
        $vendor = self::neutral();

        $this->arrives($reworked[0], $vendor);
        $this->arrives($reworked[1], $vendor);
        $this->passAt('+30 minutes');

        self::assertSame([['bin/check'], ['bin/check']], array_values(array_map(static fn (ReviewBrief $brief): array => [...$brief->protected->changes->paths ?? []], $vendor->briefs)));
        self::assertSame([], $this->verdictRequests());
        self::assertSame([ProtectedAskState::Approved, 1], [$this->answerAtTheHead(), $this->shown()[0]]);
    }

    public function testAnApprovedFloorCarriesToAReworkThatLeavesEveryFloorFileAsItWas(): void
    {
        $first = $this->openedWithAnApprovedFloor();
        $this->push('src/Thing.php', "reworked\n");

        $this->passAt('+20 minutes');

        self::assertSame(ProtectedAskState::Approved, $this->answerAtTheHead());
        self::assertSame([1, ['owner_asked first', 'owner_approved_head first']], [$this->shown()[0], $this->ownerLines(['first' => $first, 'rework' => $this->head])]);
    }

    /**
     * @return iterable<string, array{Closure(string): void}>
     */
    public static function reworksOfAnApprovedFloor(): iterable
    {
        yield 'other bytes' => [static function (string $tree): void {
            file_put_contents($tree.'/gates/rule', "changed again\n");
        }];
        yield 'the executable bit' => [static function (string $tree): void {
            chmod($tree.'/gates/rule', 0o755);
        }];
        yield 'the file deleted' => [static function (string $tree): void {
            unlink($tree.'/gates/rule');
        }];
        yield 'the file renamed' => [static function (string $tree): void {
            rename($tree.'/gates/rule', $tree.'/gates/other');
        }];
        yield 'another path of the floor' => [static function (string $tree): void {
            file_put_contents($tree.'/gates/more', "changed\n");
        }];
        yield 'a path of the other floor' => [static function (string $tree): void {
            new Filesystem()->dumpFile($tree.'/.github/workflows/ci.yml', "on: push\n");
        }];
    }

    /**
     * @param Closure(string): void $change
     */
    #[DataProvider('reworksOfAnApprovedFloor')]
    public function testAReworkThatChangesAFloorEntryOrPathAsksTheOwnerAgain(Closure $change): void
    {
        $first = $this->openedWithAnApprovedFloor();
        $this->pushOf($change);

        $this->passAt('+20 minutes');

        self::assertSame(ProtectedAskState::Open, $this->answerAtTheHead());
        self::assertSame(['owner_asked first', 'owner_approved_head first', 'owner_asked rework'], $this->ownerLines(['first' => $first, 'rework' => $this->head]));
    }

    public function testTheQuestionNamesEachFloorAndEachPathThatHitsIt(): void
    {
        $this->openPullOf('gates/rule');
        $this->push('.github/workflows/ci.yml', "on: push\n");
        $this->pull->ciConclusion = null;

        $this->passAt('+0 minutes');

        self::assertStringContainsString("Floor paths:\n- secrets and permissions floor: <code>.github/workflows/ci.yml</code>\n- approval system floor: <code>gates/rule</code>", $this->lastAsk());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function decisionsBesideAnApprovedFloor(): iterable
    {
        yield 'another protected path' => ['bin/check', "changed\n", '<code>bin/check</code>'];
        yield 'a dependency change' => ['composer.json', '{"require": {"acme/tool": "^1.0"}}', '<code>acme/tool</code>'];
    }

    #[DataProvider('decisionsBesideAnApprovedFloor')]
    public function testAnotherDecisionBesideAnApprovedFloorIsAskedAboutAlone(string $path, string $content, string $named): void
    {
        $this->openedWithAnApprovedFloor();
        $this->push($path, $content);

        $this->passAt('+20 minutes');

        self::assertSame([ProtectedAskState::Open, 2], [$this->answerAtTheHead(), $this->shown()[0]]);
        self::assertStringContainsString($named, $this->lastAsk());
        self::assertStringNotContainsString('gates/rule', $this->lastAsk());
    }

    public function testAFloorApprovalWithdrawnAfterTheReworkAppearedMakesTheReworkWaitAgain(): void
    {
        $first = $this->openedWithAnApprovedFloor();
        $this->push('src/Thing.php', "reworked\n");
        $this->passAt('+20 minutes');
        self::reviewAt('2026-11-25T10:24:00Z', 'DISMISSED')($this->pull->owner, $first);

        $this->passAt('+30 minutes');

        self::assertSame([ProtectedAskState::Open, 1], [$this->answerAtTheHead(), $this->shown()[0]]);
    }

    // The floor path stays as it was, because a push approval names one commit: the push runs whatever that commit's workflow runs.
    public function testAPushApprovalAndAFloorApprovalNeverCarryToARevisedHeldCommit(): void
    {
        $this->openedWithAnApprovedFloor('.github/workflows/ci.yml');
        $held = $this->holdAPush();
        $this->lookAtTheHeldPush();
        $approved = $this->ownerAnswersTheHeldPush('approve');
        $this->scenario->work->checkout('intakt/ci');
        $revised = $this->scenario->work->commitFile('src/note.txt', "revised\n");
        $this->scenario->work->checkout('main');

        $looked = $this->lookAtTheHeldPush();

        self::assertSame(['push: approved by the owner for '.$held, 'push: held, the owner was asked on issue #7 to approve '.$revised], [$approved, $looked]);
    }

    public function testAPushApprovalNeverAnswersForTheMergeOfThePushedHead(): void
    {
        $held = $this->holdAPush();
        // Already there for the look at the held push, because one client answers for the issue and the pull request.
        $this->pull = new RecordedHandedOverPull(new RecordedTrust($this->clock), $held);
        $this->lookAtTheHeldPush();
        $this->ownerAnswersTheHeldPush('approve');
        $this->scenario->push('intakt/task', $held);
        $this->openPullAt($held);
        $this->pull->ciConclusion = null;

        $this->passAt('+0 minutes');

        self::assertSame(ProtectedAskState::Open, $this->answerAtTheHead());
        self::assertSame(['owner_asked pushed'], $this->ownerLines(['pushed' => $held]));
    }

    public function testAVerdictAfterTheOwnersApprovalOfItsHeadAsksNothing(): void
    {
        $this->openPullOf('bin/check');
        $this->pull->ciConclusion = null;
        $this->passAt('+0 minutes');
        $this->pull->owner->reviewed('APPROVED', '2026-11-25T10:04:00Z', ['commit_id' => $this->head]);
        $this->passAt('+10 minutes');
        [, $reviewers] = $this->started();

        $this->arrives($reviewers[0], self::loosening());

        self::assertSame([], $this->verdictRequests());
    }

    // Pushed before the request goes out, because the class then speaks of a head that is no longer the pull request's.
    public function testAHeadReplacedBeforeTheRequestGoesOutIsNeverAskedAboutForItsClass(): void
    {
        $this->openPullOf('bin/check');
        $this->pull->ciConclusion = null;
        $this->passAt('+0 minutes');
        [, $reviewers] = $this->started();
        $this->fixture->deliver($reviewers[0], self::loosening());
        $this->push('src/Thing.php', "reworked\n");

        $this->work();
        $this->passAt('+10 minutes');

        self::assertSame([], $this->verdictRequests());
        self::assertSame(1, $this->shown()[0]);
    }

    public function testADependencyBotsHeadIsAskedAboutAtTheEndAloneWhateverItsVerdictShows(): void
    {
        $this->openPullOf('bin/check');
        $this->pull->author = RecordedTrust::FOREIGN_BOT;
        new WatcherLedger($this->fixture->ledger())->changeHandedToIntakt('alpha', $this->listed());
        $this->pull->mergeable = false;
        [, $reviewers] = $this->started();
        $this->arrives($reviewers[0], self::loosening());
        $this->arrives($reviewers[1], self::loosening());
        $this->judge(self::loosening());
        $this->passAt('+0 minutes');
        $before = $this->shown();
        $this->pull->mergeable = true;
        $this->passAt('+5 minutes');

        self::assertSame([[0, []], [1, ['owner_asked protected_paths']]], [$before, $this->shown()]);
        self::assertSame([], $this->verdictRequests());
    }

    public function testAFailedReviewBesideALooseningVerdictLeavesTheDecisionToTheOwnerForGood(): void
    {
        $this->openPullOf('bin/check');
        $vendor = new VerdictPerRole(
            otherwise: self::judged(ProtectedClass::Loosens),
            failures: ['Look at part 3.' => new ProviderRejectedTheKey(new RuntimeException('401'))],
        );
        new WatcherLedger($this->fixture->ledger())->changeHandedToIntakt('alpha', $this->listed());
        $this->reviewed($vendor, QuorumPolicy::Majority);
        $this->passAt('+0 minutes');

        $this->passAt('+30 days');

        self::assertCount(1, $this->verdictRequests());
        self::assertSame(ProtectedAskState::Open, $this->answerAtTheHead());
    }

    // Dispatched by the test, because no Security engineer session runs yet (docs/plan.md, T79).
    public function testASecurityReviewThatDisagreesIsAskedAboutOnceForTheHeadItJudged(): void
    {
        $this->openPullOf('bin/check');
        $this->pull->ciConclusion = null;
        $this->passAt('+0 minutes');
        [$roundId] = $this->started();
        $disagreement = new AskAboutVerdict($roundId, new CommitId($this->head), VerdictNeed::SecurityDisagreement, reason: 'The gate passes what it failed.');

        $this->deliver($disagreement);
        $this->deliver($disagreement);

        self::assertSame([['security_disagreement', null, $this->head, $roundId]], $this->verdictRequests());
        self::assertStringContainsString('The security review of this head does not agree', $this->lastAsk());
        self::assertStringContainsString('> ` The gate passes what it failed. `', $this->lastAsk());
    }

    // On a rework whose diff question is already answered, because the request at the end then asks nothing and the head would read as approved for good.
    public function testARequestTheForgeRefusedOnEveryTryIsPostedByALaterPassOnce(): void
    {
        $this->openPullOf('bin/check');
        $this->pull->ciConclusion = null;
        $this->passAt('+0 minutes');
        $this->pull->owner->reviewed('APPROVED', '2026-11-25T10:04:00Z', ['commit_id' => $this->head]);
        $this->passAt('+10 minutes');
        $this->push('src/Thing.php', "reworked\n");
        $this->passAt('+20 minutes');
        [$roundId, $reviewers] = $this->started();
        $this->arrivesWhileTheForgeRefusesComments($reviewers[0], self::loosening());
        $lost = [$this->answerAtTheHead(), $this->verdictRequests()];

        $this->passAt('+30 minutes');
        $this->passAt('+40 minutes');

        self::assertSame([ProtectedAskState::Approved, []], $lost);
        self::assertSame([['loosening_class', 'role-1', $this->head, $roundId]], $this->verdictRequests());
        self::assertSame([ProtectedAskState::Open, 2], [$this->answerAtTheHead(), $this->shown()[0]]);
    }

    /**
     * @return iterable<string, array{Closure(self, ReviewWithReviewer): void}>
     */
    public static function deliveriesAfterALostRecord(): iterable
    {
        yield 'the other reviewer\'s verdict arrives' => [static fn (self $test, ReviewWithReviewer $other) => $test->arrives($other, self::judgedAs(null))];
        yield 'a verdict of a later round arrives' => [static function (self $test): void {
            [, $later] = $test->started();
            $test->arrives($later[0], self::loosening());
        }];
        yield 'a watcher pass finds two verdicts that show a need' => [static function (self $test, ReviewWithReviewer $other): void {
            $test->fixture->deliver($other, self::judgedAs(null));
            $test->loseTheQueue();
            $test->passAt('+10 minutes');
        }];
    }

    // The answer to the post lost, because the worker then stops between the forge's write and the ledger line; the second reviewer first, because a later look takes the reviewers in their order.
    /**
     * @param Closure(self, ReviewWithReviewer): void $next
     */
    #[DataProvider('deliveriesAfterALostRecord')]
    public function testARequestWhoseRecordWasLostIsRecordedForTheVerdictItQuotes(Closure $next): void
    {
        $this->openPullOf('bin/check');
        $this->pull->ciConclusion = null;
        $this->passAt('+0 minutes');
        [$roundId, $reviewers] = $this->started();
        $this->pull->answersComments = false;
        $this->arrivesAndFails($reviewers[1], self::loosening());
        $this->pull->answersComments = true;
        $lost = [$this->shown()[0], $this->verdictRequests()];

        $next($this, $reviewers[0]);

        self::assertSame([2, []], $lost);
        self::assertStringContainsString('A code reviewer (<code>role-2</code>) classed the protected part of this head as loosening.', $this->lastAsk());
        self::assertSame([['loosening_class', 'role-2', $this->head, $roundId]], $this->verdictRequests());
        self::assertSame(2, $this->shown()[0]);
    }

    // On a head whose decisions were never read, because it has no question of its own, so the publication asks at the end and no pass looks for a lost request.
    public function testAPublicationThatFindsAVerdictsRequestWithoutARecordRecordsItForThatVerdict(): void
    {
        $this->openPullOf('bin/check');
        $this->pull->mainInHead = str_repeat('9', 40);
        $this->pull->ciConclusion = null;
        $this->passAt('+0 minutes');
        [$roundId, $reviewers] = $this->started();
        $this->pull->answersComments = false;
        $this->arrivesAndFails($reviewers[1], self::loosening());
        $this->pull->answersComments = true;
        $this->fixture->deliver($reviewers[0], self::judgedAs(null));
        $this->loseTheQueue();
        $lost = $this->shown();

        $this->pull->ciConclusion = 'success';
        $this->judge(self::neutral());
        $this->passAt('+10 minutes');

        self::assertSame([[1, []], [1, ['owner_asked protected_paths']]], [$lost, $this->shown()]);
        self::assertSame([['loosening_class', 'role-2', $this->head, $roundId]], $this->verdictRequests());
        self::assertSame([self::WAITS], $this->statuses());
    }

    // The review comment posted first, while CI still runs, so only the request's own answer is lost.
    public function testARequestAtTheEndWhoseRecordWasLostIsNeverRecordedAsRaisedByALaterVerdict(): void
    {
        $this->openPullOf('bin/check');
        // A commit the mirror lacks, so no question about the diff takes the place of the request at the end.
        $this->pull->mainInHead = str_repeat('9', 40);
        $this->pull->ciConclusion = null;
        $this->reviewed(self::neutral());
        $this->passAt('+0 minutes');
        $this->pull->ciConclusion = 'success';
        $this->pull->answersComments = false;
        $this->failsToDeliver(fn () => $this->passAt('+10 minutes'));
        $this->pull->answersComments = true;
        $lost = $this->shown();
        [, $reviewers] = $this->started();

        $this->arrives($reviewers[0], self::loosening());

        self::assertSame([[1, []], [1, ['owner_asked protected_paths']]], [$lost, $this->shown()]);
        self::assertSame([], $this->verdictRequests());
        self::assertStringNotContainsString('loosening', $this->lastAsk());
        $this->passAt('+11 minutes');
        self::assertSame([self::DEFERRED, self::WAITS], $this->statuses());
    }

    // By a second review of the head, because the approval that says the owner has already answered comes from the first.
    public function testARequestRaisedAfterTheStatusSaysAnsweredMakesTheStatusWaitAtTheNextPassAndStaysOne(): void
    {
        $later = $this->laterReviewOfAHeadPublishedAsAnswered();
        $answered = $this->statuses();

        $this->arrives($later, self::loosening());
        $this->passAt('+31 minutes');
        $corrected = $this->statuses();
        $this->passAt('+7 days');

        self::assertSame([[self::ANSWERED], [self::ANSWERED, self::WAITS]], [$answered, $corrected]);
        self::assertSame([[self::ANSWERED, self::WAITS], 2, 1], [$this->statuses(), $this->shown()[0], count($this->verdictRequests())]);
    }

    public function testAStatusTheForgeRefusedToCorrectAfterARequestIsCorrectedByALaterPass(): void
    {
        $this->arrives($this->laterReviewOfAHeadPublishedAsAnswered(), self::loosening());
        $this->pull->takesStatuses = false;
        $this->failsToDeliver(fn () => $this->passAt('+31 minutes'));
        $this->pull->takesStatuses = true;
        $refused = $this->statuses();

        $this->passAt('+50 minutes');

        self::assertSame([[self::ANSWERED], [self::ANSWERED, self::WAITS]], [$refused, $this->statuses()]);
    }

    // Built from two halves, because a token written out in a test is one the secret scan refuses.
    public function testAKeyShapedProtectedPathIsRedactedInTheRequestAVerdictRaisesAndInItsLine(): void
    {
        $token = 'ghp_'.str_repeat('a1B2c3', 6);
        $this->openPullOf('bin/check/'.$token);
        $this->pull->ciConclusion = null;
        $this->passAt('+0 minutes');
        [, $reviewers] = $this->started();

        $this->arrives($reviewers[0], self::loosening());

        self::assertCount(1, $this->verdictRequests());
        self::assertStringContainsString("Protected paths:\n- <code>bin/check/&#91;redacted&#93;</code>", $this->lastAsk());
        self::assertStringContainsString('It drops a check.', $this->lastAsk());
        $lines = array_map(static fn (RecordedEvent $line): string => $line->event->payload, iterator_to_array($this->fixture->ledger()->readOfKinds(LedgerEventKind::OwnerAsked), false));
        self::assertStringNotContainsString($token, implode("\n", [...$lines, ...$this->pull->conversation->comments]));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function reasonsOfARequestInTwoParts(): iterable
    {
        yield 'a reason as long as one may be' => [str_pad('', 2000, 'It is so. '), true];
        yield 'a short reason' => ['It drops a check.', true];
        yield 'a reason the secret scan refuses' => ['It prints shpat_'.str_repeat('a1b2c3d4', 4).' now.', false];
    }

    // The second part refused on the first try, because the retry no longer quotes the reason and must still end the first part at the same path.
    #[DataProvider('reasonsOfARequestInTwoParts')]
    public function testARequestInTwoPartsWhoseSecondWasRefusedNamesEveryPathOnceAfterTheRetry(string $reason, bool $quoted): void
    {
        $paths = $this->openPullOfPathsForTwoParts();
        $this->pull->ciConclusion = null;
        $this->passAt('+0 minutes');
        [, $reviewers] = $this->started();
        $this->pull->takesFurtherParts = false;
        $this->arrivesAndFails($reviewers[0], new VerdictPerRole(otherwise: self::judged(ProtectedClass::Loosens, $reason)));
        $this->pull->takesFurtherParts = true;
        $first = $this->requestParts();

        $this->passAt('+10 minutes');

        $parts = $this->requestParts();
        self::assertSame([1, 2, $quoted], [count($first), count($parts), str_contains($parts[0], 'Their reason, quoted:')]);
        self::assertEachPathIsNamedOnce($paths, $parts);
        self::assertCount(1, $this->verdictRequests());
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function headsWithAndWithoutReadDecisions(): iterable
    {
        yield 'found by a later verdict' => [true];
        // Without a question of its own such a head is asked about at the end, so the publication finds the request.
        yield 'found by the publication' => [false];
    }

    // Raised for a reviewer the round never had, because no stored verdict then matches the key of the posted part, as after an edit of the comment.
    #[DataProvider('headsWithAndWithoutReadDecisions')]
    public function testARequestInTwoPartsWhoseVerdictIsNotFoundStillNamesEveryPathOnceAfterTheRetry(bool $areDecisionsRead): void
    {
        $paths = $this->openPullOfPathsForTwoParts();
        $this->pull->mainInHead = $areDecisionsRead ? $this->pull->mainInHead : str_repeat('9', 40);
        $this->pull->ciConclusion = null;
        $this->passAt('+0 minutes');
        [$roundId, $reviewers] = $this->started();
        $this->pull->takesFurtherParts = false;
        $this->failsToDeliver(fn () => $this->deliver(new AskAboutVerdict($roundId, new CommitId($this->head), VerdictNeed::LooseningClass, 'role-9', str_pad('', 2000, 'It is so. '))));
        $this->pull->takesFurtherParts = true;
        $first = $this->requestParts();

        if ($areDecisionsRead) {
            $this->arrives($reviewers[0], self::loosening());
        } else {
            $this->arrives($reviewers[0], self::neutral());
            $this->arrives($reviewers[1], self::neutral());
            $this->pull->ciConclusion = 'success';
            $this->judge(self::neutral());
            $this->passAt('+10 minutes');
        }

        $parts = $this->requestParts();
        self::assertSame([1, 2], [count($first), count($parts)]);
        self::assertEachPathIsNamedOnce($paths, $parts);
        self::assertSame([], $this->verdictRequests());
        self::assertSame('owner_asked protected_paths', array_last($this->shown()[1]));
    }

    /**
     * @return iterable<string, array{?ProtectedClass, list<string>}>
     */
    public static function classesOfARefusedApproval(): iterable
    {
        yield 'loosens' => [ProtectedClass::Loosens, ['loosening_class']];
        yield 'neutral' => [ProtectedClass::Neutral, []];
        yield 'tightens' => [ProtectedClass::Tightens, []];
        yield 'none' => [null, []];
    }

    // Refused as the reviewer does it on a cut change, because the vendor hands the refusal on in place of the approval.
    /**
     * @param list<string> $needs
     */
    #[DataProvider('classesOfARefusedApproval')]
    public function testARefusedApprovalOfACutChangeIsAskedAboutOnceAndOnlyWhenItsClassLoosens(?ProtectedClass $class, array $needs): void
    {
        $this->openPullOf('bin/check');
        $this->pull->ciConclusion = null;
        $this->passAt('+0 minutes');
        [$roundId, $reviewers] = $this->started();
        $refusing = new VerdictPerRole(otherwise: self::judged($class)->refusedAsCut());

        $this->arrives($reviewers[0], $refusing);
        $this->arrives($reviewers[1], $refusing);
        $this->judge(self::neutral());
        $this->passAt('+10 minutes');

        self::assertSame(array_map(fn (string $need): array => [$need, 'role-1', $this->head, $roundId], $needs), $this->verdictRequests());
        self::assertSame(['error: Intakt could not review this head.'], array_values(array_unique($this->statuses())));
    }

    /**
     * @return iterable<string, array{int, ProtectedClass, list<string>}>
     */
    public static function classesBesideTheProtectedPart(): iterable
    {
        yield 'neutral beside the note that it is too long' => [PromptCut::CEILING_BYTES, ProtectedClass::Neutral, ['missing_class']];
        yield 'tightens beside the note that it is too long' => [PromptCut::CEILING_BYTES, ProtectedClass::Tightens, ['missing_class']];
        yield 'loosens beside the note that it is too long' => [PromptCut::CEILING_BYTES, ProtectedClass::Loosens, ['loosening_class']];
        yield 'neutral beside a part that was shown' => [100, ProtectedClass::Neutral, []];
    }

    /**
     * @param list<string> $needs
     */
    #[DataProvider('classesBesideTheProtectedPart')]
    public function testAReassuringClassOfAPartTheReviewerWasNotShownAsksTheOwner(int $bytes, ProtectedClass $class, array $needs): void
    {
        $this->openPullOf('bin/check');
        $this->pull->ciConclusion = null;
        $this->passAt('+0 minutes');
        // Beside a long file that nobody protects, so the diff is cut and the protected part shown apart from it in every case.
        $diff = "diff --git a/bin/check b/bin/check\n+".str_repeat('x', $bytes)."\ndiff --git a/src/long.txt b/src/long.txt\n+".str_repeat('x', PromptCut::CEILING_BYTES)."\n";
        $sent = count($this->fixture->bus->messages);
        $this->fixture->startWithDiffAtHead(RecordedHandedOverPull::ADDRESS, $this->head, $diff);

        $reviewer = array_slice($this->fixture->bus->messages, $sent)[0] ?? self::fail('The round sends its first reviewer.');
        $this->arrives($reviewer, self::judgedAs($class));

        self::assertSame($needs, array_column($this->verdictRequests(), 0));
    }

    // Dispatched by the test, because no stored verdict holds the security review's disagreement.
    public function testALostRecordOfASecurityReviewsRequestIsRecordedAsItsDisagreement(): void
    {
        $this->openPullOf('bin/check');
        $this->pull->ciConclusion = null;
        $this->passAt('+0 minutes');
        [$roundId, $reviewers] = $this->started();
        $this->pull->answersComments = false;
        $this->failsToDeliver(fn () => $this->deliver(new AskAboutVerdict($roundId, new CommitId($this->head), VerdictNeed::SecurityDisagreement, reason: 'The gate passes what it failed.')));
        $this->pull->answersComments = true;

        $this->arrives($reviewers[0], self::loosening());

        self::assertSame([['security_disagreement', null, $this->head, $roundId]], $this->verdictRequests());
        self::assertSame(2, $this->shown()[0]);
    }

    public function testAPassThatFindsThePublicationLockHeldLeavesTheLostRequestToTheNext(): void
    {
        $this->openPullOf('bin/check');
        $this->pull->ciConclusion = null;
        $this->passAt('+0 minutes');
        [, $reviewers] = $this->started();
        $this->arrivesWhileTheForgeRefusesComments($reviewers[0], self::loosening());
        $lock = self::getContainer()->get(PublicationHolds::class)->tryToHold('alpha', RecordedHandedOverPull::ADDRESS);
        self::assertInstanceOf(LockInterface::class, $lock);

        $this->passAt('+10 minutes');
        $held = count($this->verdictRequests());
        $lock->release();
        $this->passAt('+20 minutes');

        self::assertSame([0, 1], [$held, count($this->verdictRequests())]);
    }

    public function testALostRequestOfAWithdrawnRoundIsNotPosted(): void
    {
        $this->openPullOf('bin/check');
        $this->pull->ciConclusion = null;
        $this->passAt('+0 minutes');
        [$roundId, $reviewers] = $this->started();
        $this->arrivesWhileTheForgeRefusesComments($reviewers[0], self::loosening());
        self::getContainer()->get(ReviewRounds::class)->withLockedRound(Uuid::fromString($roundId), static fn (ReviewRound $round) => $round->markVerdictsStale());

        $this->passAt('+10 minutes');

        self::assertSame([], $this->verdictRequests());
    }

    // The listener queues nothing then, because only the pass records whose pull request it is.
    public function testAVerdictFromBeforeTheHandOverWasRecordedIsAskedAboutByThatPass(): void
    {
        $this->openPullOf('bin/check');
        $this->pull->ciConclusion = null;
        [, $reviewers] = $this->started();
        $this->arrives($reviewers[0], self::loosening());
        $before = count($this->verdictRequests());

        $this->passAt('+0 minutes');

        self::assertSame([0, 1], [$before, count($this->verdictRequests())]);
    }

    #[DataProvider('reasonsWithASecret')]
    public function testAReasonTheSecretScanRefusesIsLeftOutOfTheRequest(string $reason, string $token): void
    {
        $request = $this->requestAfterTheReason($reason);

        self::assertSame($token, new Redaction()->redact($token));
        self::assertCount(1, $this->verdictRequests());
        self::assertStringContainsString('classed the protected part of this head as loosening', $request);
        self::assertStringNotContainsString('Their reason', $request);
    }

    // Built from two halves, because a token written out in a test is one the secret scan refuses.
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function reasonsWithASecret(): iterable
    {
        $token = 'shpat_'.str_repeat('a1b2c3d4', 4);
        $bounded = 'npm_'.str_repeat('a1B2c3D4e', 4);

        yield 'inside a sentence' => ['It prints '.$token.' now.', $token];
        yield 'in angle brackets' => ['It prints <'.$token.'> now.', $token];
        yield 'after a lone angle bracket' => ['It prints a<b and '.$token.' now.', $token];
        yield 'right after an entity written out' => ['It prints &#97;'.$bounded.' now.', $bounded];
        yield 'after a line break' => ["It prints\n".$bounded.' now.', $bounded];
        yield 'after a control byte' => ["It prints\0".$bounded.' now.', $bounded];
        yield 'before a line break written out' => ['It prints "'.$bounded.'\n" now.', $bounded];
    }

    // One byte over the limit, because a cut there takes the token's last character and the scan then misses the rest.
    public function testAReasonTooLongToQuoteIsLeftOutSoNoSecretIsPostedWithoutItsEnd(): void
    {
        $token = 'shpat_'.str_repeat('a1b2c3d4', 4);

        $request = $this->requestAfterTheReason(str_pad('', 2001 - strlen($token), 'It is so. ').$token);

        self::assertCount(1, $this->verdictRequests());
        self::assertStringContainsString("\nTheir reason cannot be quoted whole here, so it is left out.\n", $request);
        self::assertStringNotContainsString('shpat', html_entity_decode($request, ENT_QUOTES | ENT_HTML5));
    }

    public function testAReasonAtTheLimitIsQuotedWhole(): void
    {
        $reason = str_pad('', 1998, 'It is so. ').'é';

        self::assertStringContainsString("\n> ` ".$reason." `\n", $this->requestAfterTheReason($reason));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function reasonsThatTryToLeaveTheirCodeSpan(): iterable
    {
        yield 'a mention and an address over two lines' => ["Ask @someone</code>\nat https://example.invalid/x", '` Ask @someone</code> at https://example.invalid/x `'];
        yield 'a backtick before an address' => ['It drops ` https://example.invalid/x', '`` It drops ` https://example.invalid/x ``'];
        yield 'backticks at both ends' => ['``a`` or `@someone`', '``` ``a`` or `@someone` ```'];
        yield 'a reference to another project' => ['See `x` in acme/other#12.', '`` See `x` in acme/other#12. ``'];
        yield 'the longest run a fence can enclose' => [str_repeat('`', 79).' @someone', str_repeat('`', 80).' '.str_repeat('`', 79).' @someone '.str_repeat('`', 80)];
    }

    #[DataProvider('reasonsThatTryToLeaveTheirCodeSpan')]
    public function testAReasonIsQuotedInACodeSpanNothingInItCanEnd(string $reason, string $quoted): void
    {
        self::assertStringContainsString("Their reason, quoted:\n> ".$quoted."\n", $this->requestAfterTheReason($reason));
    }

    public function testAReasonWithMoreBackticksThanACodeSpanCanEncloseIsLeftOut(): void
    {
        $request = $this->requestAfterTheReason(str_repeat('`', 80).' @someone');

        self::assertCount(1, $this->verdictRequests());
        self::assertStringContainsString("\nTheir reason cannot be quoted whole here, so it is left out.\n", $request);
        self::assertStringNotContainsString('@someone', $request);
    }

    // Built from two halves, because a token written out in a test is one the secret scan refuses.
    public function testASecretInAReasonIsRedactedFromTheRequest(): void
    {
        $token = 'ghp_'.str_repeat('a1B2c3', 6);
        $this->openPullOf('bin/check');
        $this->pull->ciConclusion = null;
        $this->passAt('+0 minutes');
        [, $reviewers] = $this->started();

        $this->arrives($reviewers[0], new VerdictPerRole(otherwise: self::judged(ProtectedClass::Loosens, 'It prints '.$token.' now.')));

        self::assertCount(1, $this->verdictRequests());
        self::assertStringContainsString('classed the protected part of this head as loosening', $this->lastAsk());
        self::assertStringContainsString('> ` It prints [redacted] now. `', $this->lastAsk());
        self::assertStringNotContainsString($token, implode("\n", $this->pull->conversation->comments));
    }

    public static function tearDownAfterClass(): void
    {
        self::compiledContainers()->remove();
        parent::tearDownAfterClass();
    }

    public function testAWaitingHeadGetsNoReviewRequestOrPushWhileMainChangesTheSameProtectedFile(): void
    {
        $this->letTheWatcherStartRoundsOnGit();
        $this->reviewedHeadBesideTheSameFileOnMain(self::neutral());
        $this->passAt('+15 minutes');
        $shown = fn (): array => [$this->shown(), $this->statuses(), count($this->fixture->storedRounds()), $this->scenario->updatesOf('intakt/task'), $this->answerAtTheHead(), $this->linesWithTheirHeads(['waiting' => $this->head])];
        $before = $shown();

        $this->mainChangesTheSameFile();
        $this->passAt('+20 minutes');
        $this->passAt('+7 days');

        $lines = ['change_handed_to_intakt waiting', 'hand_over_publication_queued waiting', 'head_pending waiting', 'owner_decisions_shown waiting', 'owner_asked waiting', 'owner_findings_published waiting', 'round_queued waiting'];
        self::assertSame([[1, ['owner_asked protected_paths']], [self::WAITS], 1, 1, ProtectedAskState::Open, $lines], $before);
        self::assertSame($before, $shown());
    }

    public function testACleanMergeOfMainKeepsVerdictsAndApprovalAndGetsAClassOfItsOwnOnceItsCiIsGreen(): void
    {
        $this->letTheWatcherStartRoundsOnGit();
        $reviewed = $this->approvedHeadBesideTheSameFileOnMain();
        $first = $this->head;
        $this->mergeMainAlone();
        $before = count($this->fixture->bus->messages);
        $vendor = self::rejecting(ProtectedClass::Tightens);

        $ciPending = $this->passWithCi(null, '+20 minutes');
        $ciFailed = $this->passWithCi('failure', '+30 minutes');
        $ciGreen = $this->passWithCi('success', '+40 minutes');
        $this->reviewersAnswer($before, $vendor);
        $this->passAt('+50 minutes');

        // Both statuses are of the head before the merge, because nothing is reviewed or published before CI passed on the merged one.
        $held = [ProtectedAskState::Approved, 1, [self::WAITS, self::ANSWERED]];
        self::assertSame([$held, $held, [ProtectedAskState::Approved, 2, [self::WAITS, self::ANSWERED]]], [$ciPending, $ciFailed, $ciGreen]);
        self::assertSame([2, [['approve', 'tightens'], ['approve', 'tightens']]], [$vendor->calls, $this->votesAndClassesOf($this->startedRoundAtTheHead())]);
        self::assertSame([$reviewed], $this->keptFrom());
        self::assertSame([ProtectedAskState::Approved, [self::WAITS, self::ANSWERED, self::ANSWERED]], [$this->answerAtTheHead(), $this->statuses()]);
        // Every line of both heads, because a second question or a round queued before CI turned green would show as one line more.
        self::assertSame([
            'change_handed_to_intakt first',
            'hand_over_publication_queued first',
            'head_pending first',
            'owner_decisions_shown first',
            'owner_asked first',
            'owner_findings_published first',
            'round_queued first',
            'owner_approved_head first',
            'head_pending merged',
            'owner_decisions_shown merged',
            'head_red merged',
            'round_queued merged',
            'owner_findings_published merged',
        ], $this->linesWithTheirHeads(['first' => $first, 'merged' => $this->head]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function protectedFolders(): iterable
    {
        yield 'on no floor' => ['bin/check'];
        yield 'on a floor' => ['gates'];
    }

    #[DataProvider('protectedFolders')]
    public function testACleanMergeThatRenamesAnotherFileOfTheHeadIntoAProtectedPathAsksTheOwnerAgain(string $protected): void
    {
        $this->move = HeadMoveKind::CleanMergeOfBase;
        $this->scenario->commitOn('main', 'src/Rule.php', self::checkOf('first', 'last'));
        $this->scenario->updateMainInTheMirror();
        $this->scenario->branch('intakt/task', 'src/Rule.php', self::checkOf('changed', 'last'));
        $this->openPullAt($this->scenario->commitOn('intakt/task', $protected.'/first', "changed\n"));
        $this->pull->ciConclusion = null;
        $this->passAt('+0 minutes');
        self::reviewAt('2026-11-25T10:04:00Z', 'APPROVED')($this->pull->owner, $this->head);
        $this->passAt('+10 minutes');
        $approved = $this->answerAtTheHead();

        $this->mainRenames('src/Rule.php', $protected.'/second');
        $this->head = $this->scenario->mergeMainOn('intakt/task');
        $this->showTheMergedHead();
        $this->passAt('+20 minutes');

        self::assertSame([ProtectedAskState::Approved, ProtectedAskState::Open, 2], [$approved, $this->answerAtTheHead(), $this->shown()[0]]);
        self::assertStringContainsString('<code>'.$protected.'/second</code>', $this->lastAsk());
    }

    // One for one, because both heads then show a single protected path with the same redacted name.
    #[DataProvider('protectedFolders')]
    public function testACleanMergeThatTradesAnApprovedPathForAnotherWithTheSameRedactedNameAsksTheOwnerAgain(string $protected): void
    {
        [$first, $second] = [$protected.'/ghp_'.str_repeat('a1B2c3', 6), $protected.'/ghp_'.str_repeat('d4E5f6', 6)];
        $this->move = HeadMoveKind::CleanMergeOfBase;
        $this->scenario->commitOn('main', 'src/Rule.php', self::checkOf('first', 'last'));
        $this->scenario->updateMainInTheMirror();
        $this->scenario->branch('intakt/task', 'src/Rule.php', self::checkOf('changed', 'last'));
        $this->openPullAt($this->scenario->commitOn('intakt/task', $first, "changed\n"));
        $this->pull->ciConclusion = null;
        $this->passAt('+0 minutes');
        self::reviewAt('2026-11-25T10:04:00Z', 'APPROVED')($this->pull->owner, $this->head);
        $this->passAt('+10 minutes');
        $approved = [$this->answerAtTheHead(), $this->shownPaths()];

        $this->scenario->commitOn('main', $first, "changed\n");
        $this->mainRenames('src/Rule.php', $second);
        $this->head = $this->scenario->mergeMainOn('intakt/task');
        $this->showTheMergedHead();
        $this->passAt('+20 minutes');

        self::assertSame([ProtectedAskState::Approved, [$protected.'/[redacted]']], $approved);
        self::assertSame([ProtectedAskState::Open, [$protected.'/[redacted]'], 2], [$this->answerAtTheHead(), $this->shownPaths(), $this->shown()[0]]);
    }

    // The checkout goes while the decision is read, because only that order shows a second look at git losing the votes.
    public function testAKeptDecisionKeepsEveryVoteAlsoWhenGitFailsAfterTheMergeWasProven(): void
    {
        $reviewed = $this->approvedHeadBesideTheSameFileOnMain();
        $this->mergeMainAlone();
        $merged = $this->fixture->round($this->deliveredOnGit(self::neutral()));
        $gone = new AfterFirstReadOf($this->fixture->ledger(), LedgerEventKind::JudgeDone, fn () => new Filesystem()->remove($this->scenario->work->path.'/.git'));

        $kept = $this->fixture->keptDecisions($gone)->of($merged);

        self::assertDirectoryDoesNotExist($this->scenario->work->path.'/.git');
        self::assertSame([$reviewed, [Decision::Approve, Decision::Approve]], [$kept?->keptFrom, array_values($kept->votes ?? [])]);
    }

    public function testARejectionPublishedOnlyAfterTheCleanMergeCountsAsOneReviewCycle(): void
    {
        $this->move = HeadMoveKind::CleanMergeOfBase;
        $this->scenario->commitOn('main', 'bin/check', self::checkOf('first', 'last'));
        $this->scenario->updateMainInTheMirror();
        $this->openPullOf('bin/check', self::checkOf('changed', 'last'));
        $this->pull->ciConclusion = null;
        $this->passAt('+0 minutes');
        $reviewed = $this->reviewedOnGit(self::rejecting(ProtectedClass::Neutral));
        $this->loseTheQueue();
        $this->mergeMainAlone();

        $this->passAt('+10 minutes');
        $unpublished = [$this->fixture->round($reviewed)->publishedAt(), $this->reviewCycles()];
        $this->reviewedOnGit(self::neutral());
        $this->passAt('+20 minutes');

        self::assertSame([null, 0], $unpublished);
        self::assertSame([[$reviewed], 1], [$this->keptFrom(), $this->reviewCycles()]);
    }

    /**
     * @return iterable<string, array{Closure(self): void}>
     */
    public static function pushesThatAreNoMergeAlone(): iterable
    {
        yield 'a commit beside the merge' => [static function (self $test): void {
            $test->mergeMainAlone();
            $test->push('src/Thing.php', "more\n");
        }];
        yield 'an edit hidden in the merge' => [static function (self $test): void {
            $test->mainChangesTheSameFile();
            $test->scenario->work->checkout('intakt/task');
            $test->head = $test->scenario->work->mergeChanging('main', 'a.txt', "hidden\n");
            $test->scenario->push('intakt/task', $test->head);
            $test->scenario->work->checkout('main');
            $test->showTheMergedHead();
        }];
    }

    /**
     * @param Closure(self): void $push
     */
    #[DataProvider('pushesThatAreNoMergeAlone')]
    public function testAPushWithMoreThanACleanMergeKeepsNeitherApprovalNorVerdicts(Closure $push): void
    {
        $this->approvedHeadBesideTheSameFileOnMain();
        $push($this);
        $this->pull->ciConclusion = null;
        $this->passAt('+20 minutes');

        $anew = $this->reviewedOnGit(self::rejecting(ProtectedClass::Neutral));

        self::assertSame([ProtectedAskState::Open, 2], [$this->answerAtTheHead(), $this->shown()[0]]);
        self::assertSame([['changes', 'neutral'], ['changes', 'neutral']], $this->votesAndClassesOf($anew));
        self::assertSame([], $this->keptFrom());
    }

    public function testAnApprovalWithdrawnAfterACleanMergeMakesTheMergedHeadWaitWithoutASecondRequest(): void
    {
        $this->approvedHeadBesideTheSameFileOnMain();
        $reviewed = $this->head;
        $this->mergeMainAlone();
        $this->pull->ciConclusion = null;
        $this->passAt('+20 minutes');
        self::reviewAt('2026-11-25T10:24:00Z', 'DISMISSED')($this->pull->owner, $reviewed);

        $this->passAt('+30 minutes');

        self::assertSame([ProtectedAskState::Open, 1], [$this->answerAtTheHead(), $this->shown()[0]]);
    }

    // Main takes one of the two files over, because only a merge that shows less gives the decision a name of its own.
    public function testAnApprovalGivenOnAMergeThatShowsLessAndWithdrawnThereAsksTheOwnerAboutTheMergedHead(): void
    {
        $this->move = HeadMoveKind::CleanMergeOfBase;
        $this->scenario->branch('intakt/task', 'gates/first', "changed\n");
        $this->openPullAt($this->scenario->commitOn('intakt/task', 'gates/second', "changed\n"));
        $this->pull->ciConclusion = null;
        $this->passAt('+0 minutes');
        self::reviewAt('2026-11-25T10:04:00Z', 'APPROVED')($this->pull->owner, $this->head);
        $this->passAt('+10 minutes');
        $this->scenario->commitOn('main', 'gates/second', "changed\n");
        $this->scenario->updateMainInTheMirror();
        $this->head = $this->scenario->mergeMainOn('intakt/task');
        $this->showTheMergedHead();
        $this->passAt('+20 minutes');
        $kept = [$this->answerAtTheHead(), $this->shownPaths(), $this->shown()[0]];

        // Beside the first head's approval, which stays on GitHub and must not count again.
        $this->pull->owner->reviewed('DISMISSED', '2026-11-25T10:24:00Z', ['commit_id' => $this->head]);
        $this->passAt('+30 minutes');
        $this->passAt('+40 minutes');

        self::assertSame([ProtectedAskState::Approved, ['gates/first'], 1], $kept);
        self::assertSame([ProtectedAskState::Open, 2], [$this->answerAtTheHead(), $this->shown()[0]]);
        self::assertStringContainsString($this->head, $this->lastAsk());
    }

    // Main takes one of the two files over and gives it back, so the second merge of the approved head shows the whole change again under its first name.
    public function testASendBackOfAMergeThatShowsLessHoldsAnotherMergeOfTheApprovedHeadUntilTheOwnerIsAskedAgain(): void
    {
        $this->move = HeadMoveKind::CleanMergeOfBase;
        $this->scenario->commitOn('main', 'gates/second', "first\n");
        $this->scenario->updateMainInTheMirror();
        $this->scenario->branch('intakt/task', 'gates/first', "changed\n");
        $this->openPullAt($this->scenario->commitOn('intakt/task', 'gates/second', "changed\n"));
        $this->scenario->work->checkout('intakt/task');
        $this->scenario->work->checkoutNewBranch('intakt/again');
        $this->pull->ciConclusion = null;
        $this->passAt('+0 minutes');
        self::reviewAt('2026-11-25T10:04:00Z', 'APPROVED')($this->pull->owner, $this->head);
        $this->passAt('+10 minutes');
        $this->scenario->commitOn('main', 'gates/second', "changed\n");
        $this->scenario->updateMainInTheMirror();
        $this->head = $this->scenario->mergeMainOn('intakt/task');
        $this->showTheMergedHead();
        $this->passAt('+20 minutes');
        $states = [$this->answerAtTheHead()];
        $this->pull->owner->reviewed('CHANGES_REQUESTED', '2026-11-25T10:24:00Z', ['commit_id' => $this->head, 'body' => 'Stop.']);
        $this->passAt('+30 minutes');
        $states[] = $this->answerAtTheHead();

        $this->scenario->commitOn('main', 'gates/second', "first\n");
        $this->scenario->updateMainInTheMirror();
        $this->head = $this->scenario->mergeMainOn('intakt/again');
        $this->scenario->move('intakt/task', $this->head);
        $this->showTheMergedHead();
        $this->passAt('+40 minutes');
        $states[] = $this->answerAtTheHead();
        $requests = [$this->shown()[0]];
        $this->reviewed(self::neutral());
        $this->pull->ciConclusion = 'success';
        $this->passAt('+50 minutes');
        $requests[] = $this->shown()[0];

        self::assertSame([ProtectedAskState::Approved, ProtectedAskState::SentBack, ProtectedAskState::Open], $states);
        self::assertSame([['gates/first', 'gates/second'], [1, 2]], [$this->shownPaths(), $requests]);
        self::assertStringContainsString($this->head, $this->lastAsk());
    }

    /**
     * @return iterable<string, array{VerdictPerRole, ?string, string}>
     */
    public static function classesThatAskAboutAMergedHead(): iterable
    {
        yield 'a loosening class' => [self::loosening(), 'loosens', 'loosening_class'];
        yield 'no class, because the call failed' => [new VerdictPerRole(failure: new RuntimeException('gone')), null, 'missing_class'];
        yield 'no class, because the answer was unreadable' => [new VerdictPerRole(failure: VerdictUnreadable::becauseKeySafe('no verdict')), null, 'missing_class'];
        yield 'no class, because no provider is left' => [new VerdictPerRole(failure: new NoProviderLeft('none', new RuntimeException('gone'))), null, 'missing_class'];
    }

    #[DataProvider('classesThatAskAboutAMergedHead')]
    public function testAMergedHeadKeepsItsVotesAndIsAskedAboutForItsOwnClass(VerdictPerRole $vendor, ?string $class, string $need): void
    {
        $this->approvedHeadBesideTheSameFileOnMain();
        $this->mergeMainAlone();
        $this->pull->ciConclusion = null;
        $this->passAt('+20 minutes');

        $kept = $this->reviewedOnGit($vendor);

        self::assertSame([['approve', $class], ['approve', $class]], $this->votesAndClassesOf($kept));
        self::assertSame([[$need, $this->head]], array_map(static fn (array $request): array => [$request[0], $request[2]], $this->verdictRequests()));
        self::assertSame(ProtectedAskState::Open, $this->answerAtTheHead());
    }

    public function testACleanMergeWithoutAProtectedPartKeepsTheVotesWithoutCallingAReviewer(): void
    {
        $this->move = HeadMoveKind::CleanMergeOfBase;
        $this->openPullOf('src/Thing.php');
        $this->pull->ciConclusion = null;
        $this->passAt('+0 minutes');
        $reviewed = $this->reviewedOnGit(new VerdictPerRole());
        $this->passAt('+10 minutes');
        $this->mergeMainAlone();
        $vendor = self::rejecting(ProtectedClass::Neutral);

        $kept = $this->reviewedOnGit($vendor);

        self::assertSame([0, [['approve', null], ['approve', null]]], [$vendor->calls, $this->votesAndClassesOf($kept)]);
        self::assertSame([$reviewed], $this->keptFrom());
    }

    public function testAChangedTaskGetsAFullReviewAlsoOnACleanMerge(): void
    {
        $this->approvedHeadBesideTheSameFileOnMain();
        $this->mergeMainAlone();

        $anew = $this->reviewedOnGit(self::rejecting(ProtectedClass::Neutral), 'Another task.');

        self::assertSame([['changes', 'neutral'], ['changes', 'neutral']], $this->votesAndClassesOf($anew));
        self::assertSame([], $this->keptFrom());
    }

    public function testARejectionIsKeptWithItsFindingsAndCountsAsOneReviewCycle(): void
    {
        $this->reviewedHeadBesideTheSameFileOnMain(self::rejecting(ProtectedClass::Neutral));
        $this->mergeMainAlone();
        $this->pull->ciConclusion = null;
        $this->passAt('+20 minutes');

        $kept = $this->reviewedOnGit(self::neutral());
        $this->passAt('+30 minutes');

        self::assertSame([['changes', 'neutral'], ['changes', 'neutral']], $this->votesAndClassesOf($kept));
        self::assertSame([1, 1], [count($this->keptFrom()), $this->reviewCycles()]);
        // One of each reviewer, because the kept verdicts repeat the findings under the ids they have.
        self::assertCount(2, $this->fixture->storedFindings(RecordedHandedOverPull::ADDRESS));
    }

    public function testACleanMergeOfAHeadHandedOverForAP1ThatCameBackTwiceDoesNotGoToLanding(): void
    {
        // Before any round, because the rig empties the tables it lands from.
        $landing = $this->landingOnTheRemote();
        $this->move = HeadMoveKind::CleanMergeOfBase;
        $sameP1 = self::flagging(Severity::P1);
        $this->openPullOf('src/Thing.php');
        $this->pull->ciConclusion = null;
        $handedOver = $this->reviewedOnEachPushOf($sameP1, 'first', 'second', 'third');
        $this->mergeMainAlone();
        $this->passAt('+9 minutes');
        $this->reviewedOnGit($sameP1);
        $this->passAt('+10 minutes');
        $this->passAt('+12 minutes');

        foreach ($this->fixture->queuedHandOffs() as $handOff) {
            $this->fixture->handOff($handOff, $landing->queue());
        }

        $outcomes = array_map(static fn (RecordedEvent $line): ?string => PayloadFields::of($line)->text('outcome'), iterator_to_array($this->fixture->ledger()->readOfKinds(LedgerEventKind::BudgetHeadSettled), false));
        self::assertSame([[$handedOver], 1], [$this->keptFrom(), count(iterator_to_array($this->fixture->ledger()->readOfKinds(LedgerEventKind::RecurringP1HandedOver), false))]);
        self::assertSame([['replaced', 'with_the_maintainer'], null], [$outcomes, $landing->holderOf('alpha')]);
    }

    // At the budget, because only its `merge` would queue the merged head for landing, and with no protected path, because landing then asks nobody else.
    public function testACleanMergeOfAHeadTheOwnerSentBackIsReviewedInFullAndNotQueuedForLanding(): void
    {
        $landing = $this->landingOnTheRemote();
        $this->openOrdinaryPull();
        $sentBack = $this->reviewedOnEachPushOf(self::flagging(Severity::P2), 'first', 'second', 'third');
        self::assertSame([$sentBack], array_map(static fn (HandBudgetHeadToLanding $queued): string => $queued->roundId, $this->fixture->queuedHandOffs()));
        self::reviewAt('2026-11-25T10:04:00Z', 'CHANGES_REQUESTED')($this->pull->owner, $this->head);
        $this->passAt('+5 minutes');
        $this->mergeMainAlone();
        $this->passAt('+6 minutes');

        $this->assertTheMergedHeadIsReviewedInFull();

        foreach ($this->fixture->queuedHandOffs() as $handOff) {
            $this->fixture->handOff($handOff, $landing->queue());
        }
        self::assertSame([1, null], [count($this->fixture->queuedHandOffs()), $landing->holderOf('alpha')]);
    }

    // On the second head, because the P1 comes back there and goes to the escalation, while only a third one hands it over.
    public function testACleanMergeOfAHeadWithAnEscalatedP1IsReviewedInFull(): void
    {
        $this->openOrdinaryPull();
        $this->reviewedOnEachPushOf(self::flagging(Severity::P1), 'first', 'second');
        self::assertCount(1, iterator_to_array($this->fixture->ledger()->readOfKinds(LedgerEventKind::RecurringP1Found), false));
        $this->mergeMainAlone();
        $this->passAt('+5 minutes');

        $this->assertTheMergedHeadIsReviewedInFull();
    }

    // Its verdict step never ran, because that is the state in which the objection counts and yet no judged round shows it.
    #[TestWith([true])]
    #[TestWith([false])]
    public function testACleanMergeOfAHeadWithALaterUnjudgedRoundIsReviewedInFull(bool $hasAnswers): void
    {
        $this->openOrdinaryPull();
        $this->reviewedOnGit(new VerdictPerRole());
        $this->passAt('+1 minute');
        $this->openedAgain($hasAnswers ? self::flagging(Severity::P2) : null);
        $this->mergeMainAlone();
        $this->passAt('+5 minutes');

        $this->assertTheMergedHeadIsReviewedInFull();
    }

    // By the ledger line alone, because the watcher can record an answer on the first head after main was merged into it.
    public function testASecondCleanMergeIsReviewedInFullOnceTheFirstHeadIsSentBack(): void
    {
        $this->openOrdinaryPull();
        $reviewed = $this->reviewedOnGit(new VerdictPerRole());
        $first = $this->head;
        $this->passAt('+1 minute');
        $this->mergeMainAlone();
        $this->passAt('+2 minutes');
        $this->reviewedOnGit(new VerdictPerRole());
        $this->passAt('+3 minutes');
        self::assertSame([$reviewed], $this->keptFrom());
        $this->append(LedgerEventKind::OwnerSentBackHead, ['project' => 'alpha', 'change' => RecordedHandedOverPull::ADDRESS, 'head' => $first, 'decided_at' => '2026-11-25T10:04:00+00:00', 'note' => 'Stop.']);
        $this->scenario->commitOn('main', 'main.txt', "moved again\n");
        $this->scenario->updateMainInTheMirror();
        $this->head = $this->scenario->mergeMainOn('intakt/task');
        $this->showTheMergedHead();
        $this->passAt('+5 minutes');

        $this->assertTheMergedHeadIsReviewedInFull($reviewed);
    }

    // Both merges are made on the first head, so only the decision they share ties them together.
    /**
     * @param Closure(self): void $reject
     */
    #[DataProvider('rejectionsOfAMerge')]
    public function testAnotherCleanMergeOfTheSameHeadIsReviewedInFullOnceTheFirstMergeIsRejected(Closure $reject): void
    {
        $this->openOrdinaryPull();
        $reviewed = $this->reviewedOnGit(new VerdictPerRole());
        $first = $this->head;
        $this->passAt('+1 minute');
        $this->mergeMainAlone();
        $this->passAt('+2 minutes');
        $this->reviewedOnGit(new VerdictPerRole());
        $this->passAt('+3 minutes');
        self::assertSame([$reviewed], $this->keptFrom());
        $reject($this);
        $this->mergeANewerMainInto($first);
        $this->passAt('+6 minutes');

        $this->assertTheMergedHeadIsReviewedInFull($reviewed);
    }

    /**
     * @return iterable<string, array{Closure(self): void}>
     */
    public static function rejectionsOfAMerge(): iterable
    {
        yield 'the owner sent it back' => [static function (self $test): void {
            self::reviewAt('2026-11-25T10:04:00Z', 'CHANGES_REQUESTED')($test->pull->owner, $test->head);
            $test->passAt('+5 minutes');
        }];
        yield 'the owner sent it back and no pass came before the next merge' => [static function (self $test): void { self::reviewAt('2026-11-25T10:04:00Z', 'CHANGES_REQUESTED')($test->pull->owner, $test->head); }];
        yield 'a later round of it asks for changes' => [static function (self $test): void { $test->openedAgain(self::flagging(Severity::P2)); }];
        yield 'its verdict was withdrawn' => [static function (self $test): void {
            $kept = $test->entities()->getRepository(ReviewRound::class)->findOneBy(['change.number' => 2]) ?? self::fail('The first merge has no round.');
            $kept->markVerdictsStale();
            $test->entities()->flush();
        }];
    }

    // Against the full reviews above, because a rule that kept nothing at all would pass them too.
    public function testAnotherCleanMergeOfTheSameHeadKeepsItsVotesWhileNothingStandsAgainstTheFirstMerge(): void
    {
        $this->openOrdinaryPull();
        $reviewed = $this->reviewedOnGit(new VerdictPerRole());
        $first = $this->head;
        $this->passAt('+1 minute');
        $this->mergeMainAlone();
        $this->passAt('+2 minutes');
        $this->reviewedOnGit(new VerdictPerRole());
        $this->passAt('+3 minutes');
        $this->mergeANewerMainInto($first);
        $this->passAt('+6 minutes');

        $vendor = new VerdictPerRole();
        $this->reviewedOnGit($vendor);

        self::assertSame([0, [$reviewed, $reviewed]], [$vendor->calls, $this->keptFrom()]);
    }

    // The second reviewer rejects, because only then does the first one's approval in its place show.
    public function testACleanMergeKeepsNoVoteWhenTwoReviewersOfARoundShareARole(): void
    {
        $this->secondRole = 'role-1';
        $vendor = new VerdictPerRole(['Look at part 2.' => new Verdict(
            Decision::Changes,
            [new Finding('N1', Severity::P2, 'bin/check', 1, null, 'The first line drops a check.', FixableBy::Developer, false, null, null)],
            [],
            [],
            protected: ProtectedClass::Neutral,
            protected_reason: 'It keeps the rest.',
        )], otherwise: self::judged(ProtectedClass::Neutral));
        $this->reviewedHeadBesideTheSameFileOnMain($vendor);
        $this->mergeMainAlone();
        $this->pull->ciConclusion = null;
        $this->passAt('+20 minutes');

        $anew = $this->reviewedOnGit($vendor);

        self::assertSame([['approve', 'neutral'], ['changes', 'neutral']], $this->votesAndClassesOf($anew));
        self::assertSame([], $this->keptFrom());
    }

    public function testACleanMergeGetsAFullReviewWhileAnOlderJudgedRoundHasNoReadableIdentity(): void
    {
        $this->move = HeadMoveKind::CleanMergeOfBase;
        $this->openPullOf('src/Thing.php');
        $this->pull->ciConclusion = null;
        $this->passAt('+0 minutes');
        $this->reviewedOnGit(new VerdictPerRole());
        $this->passAt('+1 minute');
        $this->push('src/Thing.php', "again\n");
        $this->reviewedOnGit(new VerdictPerRole());
        $this->passAt('+2 minutes');
        $this->mergeMainAlone();
        self::assertSame(1, $this->entities()->getConnection()->executeStatement("UPDATE review_round SET verdict_identity = '' WHERE round_number = 1"));

        $anew = $this->reviewedOnGit(self::rejecting(ProtectedClass::Neutral));

        self::assertSame(['changes', 'changes'], array_column($this->votesAndClassesOf($anew), 0));
        self::assertSame([], $this->keptFrom());
    }

    protected function setUp(): void
    {
        $this->savedServer = $_SERVER;
        $this->savedEnv = $_ENV;
        $this->locks = new LockFactory(new InMemoryStore());
        $this->install = sys_get_temp_dir().'/intakt-final-ask-'.bin2hex(random_bytes(6));
        new Filesystem()->dumpFile($this->install.'/intakt.yaml', self::PROJECTS);
        $settings = [
            'INTAKT_CONFIG' => $this->install.'/intakt.yaml',
            'WATCHER_RECORDING' => $this->install.'/recording.json',
            'GITHUB_APP_ID' => '12345',
            'GITHUB_APP_INSTALLATION_ID' => '678',
            'GITHUB_APP_PERMISSIONS' => 'contents:write,pull_requests:write,workflows:write',
            'GITHUB_APP_REPOSITORIES' => 'acme/widget,acme/gadget',
            'GITHUB_OWNER_LOGIN' => RecordedOwnerDecisions::OWNER,
            'GITHUB_APP_PRIVATE_KEY' => AppKey::generate()->private,
        ];
        foreach ($settings as $name => $value) {
            $_SERVER[$name] = $_ENV[$name] = $value;
        }

        self::ensureKernelShutdown();
        $this->containers = self::compiledContainers();
        // Keyed by the project file's text alone, because its path changes per test and the container is built from the text.
        $this->containers->useFor([self::PROJECTS]);
        self::bootKernel();
        $clock = self::getContainer()->get(ClockInterface::class);
        self::assertInstanceOf(PinnableClock::class, $clock);
        $clock->pinAt(self::START);
        $this->clock = $clock;
        $this->scenario = new MergeScenario();
        $this->answerFromRecordings();
        // Before the migrations, because the fixture empties the database into the schema of the mapping.
        $this->fixture = new RoundFixture(self::getContainer(), new ConfiguredProjectModes([]));
        $this->fixture->clock->modify(self::START);
        MigratedDatabase::in(self::$kernel ?? self::fail('The kernel is booted before the migrations.'));
    }

    protected function tearDown(): void
    {
        $this->scenario->remove();
        self::ensureKernelShutdown();
        $_SERVER = $this->savedServer;
        $_ENV = $this->savedEnv;
        $this->containers->restoreTheSharedCache();
        new Filesystem()->remove($this->install);
        parent::tearDown();
    }

    private function entities(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    // An approved head of another project with its request on the ledger, because the cap counts the heads of the whole install.
    private function waitsInAnotherProject(int $number): void
    {
        $listed = $this->listedInAnotherProject($number);
        $command = $this->fixture->commandFor($listed->id->value, 2);
        $identity = $this->fixture->identityFor(RoundFixture::TASK, $listed->head->hash);
        $this->fixture->publish(new RunReviewRound(new ReviewTarget(new ReviewSubject('beta', $this->install, RoundFixture::TASK, 'diff'), $identity), $command->panel, $command->round), self::neutral(), HeadStatus::Pending);
        $this->judged = count($this->fixture->judgings());
        $this->entities()->persist(new SeenChange('beta', $listed->id->value, $listed));
        $this->entities()->flush();
        $payload = ['project' => 'beta', 'change' => $listed->id->value, 'head' => $listed->head->hash, 'round' => 'round-'.$number, 'cause' => 'dependency_bot'];
        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent(LedgerEventKind::OwnerAsked, json_encode($payload, JSON_THROW_ON_ERROR)))->succeeded());
    }

    /**
     * @return list<string>
     */
    private function placeLines(): array
    {
        return array_map(static fn (RecordedEvent $line): string => $line->event->kind->value, iterator_to_array($this->fixture->ledger()->readOfKinds(...OwnerWaitLines::KINDS), false));
    }

    private function ownerAnswersInAnotherProject(int $number): void
    {
        new WatcherLedger($this->fixture->ledger())->ownerDecided('beta', $this->listedInAnotherProject($number), new OwnerHeadDecision(OwnerDecisionKind::Approval, new DateTimeImmutable('2026-11-25T10:12:00+00:00')));
    }

    private function freshTask(int $number): Task
    {
        return new Task($number, 'Task '.$number, null, null);
    }

    // The picks and the phone alone scripted, because the slot, the owner's places and the notices are the install's own. Before anything reads the work source, because a service the container already made cannot be replaced.
    private function offering(Task ...$tasks): ScriptedNotifier
    {
        $source = self::createStub(WorkSource::class);
        $source->method('openPullRequestCount')->willReturn(0);
        $source->method('nextWork')->willReturnCallback(static function (string $project, WorkerState $worker, PassedOverTasks $passedOver) use ($tasks): WorkPick {
            $next = 'alpha' === $project ? array_find($tasks, static fn (Task $task): bool => !$passedOver->contains($task->number)) : null;

            return $next instanceof Task ? WorkPick::picked($next) : WorkPick::nothing(NothingPicked::NoTaskReady);
        });
        $notifier = new ScriptedNotifier();
        self::getContainer()->set(GitHubWorkSource::class, $source);
        self::getContainer()->set(HomeAssistantNotifier::class, $notifier);

        return $notifier;
    }

    // The step's own line, because it is the only record that ties a pull request to its task.
    private function openedByABuildOf(int $task, string $change): void
    {
        $this->append(LedgerEventKind::BuildStepEnded, ['project' => 'alpha', 'task' => (string) $task, 'step' => BuildStep::PullRequest->value, 'outcome' => BuildStepOutcome::Passed->value, 'change' => $change]);
    }

    private function fillTheSlot(): void
    {
        self::getContainer()->get('command.bus')->dispatch(new FillBuildSlot('alpha', 1), [new ReceivedStamp('async')]);
    }

    /**
     * @return list<int>
     */
    private function tasksOnTheSlot(int ...$tasks): array
    {
        $slots = self::getContainer()->get(BuildSlots::class);

        return array_values(array_filter($tasks, static fn (int $task): bool => null !== $slots->holding('alpha', $task)));
    }

    /**
     * @return list<string>
     */
    private function placeAndNoticeLines(): array
    {
        return array_map(static fn (RecordedEvent $line): string => $line->event->kind->value, iterator_to_array($this->fixture->ledger()->readOfKinds(LedgerEventKind::NoticeSending, LedgerEventKind::NoticeDelivered, LedgerEventKind::NoticeDeliveryFailed, ...OwnerWaitLines::KINDS), false));
    }

    private function needsTheOwner(int $task, string $change): void
    {
        $this->openedByABuildOf($task, $change);
        $this->append(LedgerEventKind::OwnerDecisionsShown, ['project' => 'alpha', 'change' => $change, 'head' => str_repeat('e', 40), 'decisions' => [['decision' => 'protected:1']]]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function append(LedgerEventKind $kind, array $payload): void
    {
        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent($kind, json_encode($payload, JSON_THROW_ON_ERROR)))->succeeded());
    }

    // Committed and never pushed, because a held change stays local.
    private function holdAPush(): string
    {
        $this->heldTask = new ScriptedIssue();
        $this->scenario->work->checkoutNewBranch('intakt/ci');
        $held = $this->scenario->work->commitFile('.github/workflows/deploy.yml', (string) file_get_contents(dirname(__DIR__, 4).'/Plugin/GitHubForge/Fixtures/workflows/risky.yml'));
        $this->scenario->work->checkout('main');

        return $held;
    }

    private function ownerAnswersTheHeldPush(string $command): string
    {
        $this->taskOfTheHeldPush()->byPerson($command.' '.$this->scenario->work->objectAt('intakt/ci'), RecordedOwnerDecisions::OWNER);

        return $this->lookAtTheHeldPush();
    }

    // The last line, because the ones before it name each finding of the scan.
    private function lookAtTheHeldPush(): string
    {
        $tester = new CommandTester(new Application(self::$kernel ?? self::fail('The kernel is booted before the push is looked at.'))->find('intakt:forge:push-approval'));
        $tester->execute(['repository' => $this->scenario->work->path.'/.git', 'head' => 'intakt/ci', '--project' => 'alpha', '--issue' => ScriptedIssue::NUMBER]);

        return array_last(explode("\n", trim($tester->getDisplay())));
    }

    /**
     * @return list<string>
     */
    private function placeAndPushLines(): array
    {
        return array_map(static fn (RecordedEvent $line): string => $line->event->kind->value, iterator_to_array($this->fixture->ledger()->readOfKinds(LedgerEventKind::PushApprovalAsked, LedgerEventKind::PushApprovalEnded, ...OwnerWaitLines::KINDS), false));
    }

    private function taskOfTheHeldPush(): ScriptedIssue
    {
        return $this->heldTask ?? self::fail('No push is held.');
    }

    private function listedInAnotherProject(int $number): OpenChange
    {
        return new OpenChange(new ChangeId('https://github.com/acme/gadget/pull/'.$number), new CommitId(str_repeat((string) $number, 40)), new DateTimeImmutable('2026-11-25T09:00:00+00:00'));
    }

    // The requests on the pull request and the owner's lines of the ledger, the two places a second request would show.
    /**
     * @return array{int, list<string>}
     */
    private function shown(): array
    {
        $comments = isset($this->pull) ? $this->pull->conversation->comments : [];
        $lines = $this->fixture->ledger()->readOfKinds(LedgerEventKind::OwnerAsked, LedgerEventKind::OwnerApprovedHead, LedgerEventKind::OwnerApprovalsVoided);

        return [
            count(array_filter($comments, static fn (string $comment): bool => str_starts_with($comment, '**Waiting for the owner**'))),
            array_map(static fn (RecordedEvent $line): string => rtrim($line->event->kind->value.' '.PayloadFields::of($line)->text('cause')), iterator_to_array($lines, false)),
        ];
    }

    // The owner's lines with the name of their head, because an answer must be recorded on the head it was given on.
    /**
     * @param array<string, string> $heads
     *
     * @return list<string>
     */
    private function ownerLines(array $heads): array
    {
        $lines = $this->fixture->ledger()->readOfKinds(LedgerEventKind::OwnerAsked, LedgerEventKind::OwnerApprovedHead, LedgerEventKind::OwnerSentBackHead, LedgerEventKind::OwnerApprovalsVoided);

        return array_map(static fn (RecordedEvent $line): string => $line->event->kind->value.' '.array_search(PayloadFields::of($line)->text('head'), $heads, true), iterator_to_array($lines, false));
    }

    // The landing job over the install's ledger and its own reader of the owner's answers, on the bare remote the watcher's mirror follows. Built before the first pass, because the rig empties the tables.
    private function landingOnTheRemote(): LandingRig
    {
        $rig = new LandingRig(self::getContainer());
        $rig->landOnTheRemoteOf($this->scenario);
        $rig->ownerAnswers = self::getContainer()->get(OwnerAnswers::class);
        $rig->world->protecting = new ProtectedHeadsOfMirrors(new ListProtectedChanges(new ChangedPaths(new HardenedGit())), $this->scenario->mirrors(), ['alpha' => ['bin/check']])->ofLanding(...);

        return $rig;
    }

    // Asked on the first head, approved there and carried to the rework, all through the watcher's passes; without a change of its own the rework keeps the decision.
    /**
     * @param Closure(RecordedOwnerDecisions, string): void $approve
     * @param array{string, string}                         $change
     *
     * @return array{first: string, rework: string}
     */
    private function reworkCarryingAnApproval(Closure $approve, array $change = ['src/Thing.php', "reworked\n"]): array
    {
        $this->openPullOf('composer.json', '{"require": {"acme/tool": "^1.0"}}');
        $this->push('composer.lock', self::lockFrom('https://example.invalid/a.zip'));
        $this->pull->ciConclusion = 'failure';
        $this->passAt('+0 minutes');
        $first = $this->head;
        $approve($this->pull->owner, $first);
        $this->passAt('+10 minutes');
        $this->push(...$change);
        $this->passAt('+20 minutes');

        return ['first' => $first, 'rework' => $this->head];
    }

    /**
     * @return list<string>
     */
    private function landingLines(string ...$lines): array
    {
        return array_map(static fn (string $line): string => sprintf($line, RecordedHandedOverPull::ADDRESS), array_values($lines));
    }

    // In place of the review before it, because GitHub keeps a dismissed review and only changes its state.
    /**
     * @return Closure(RecordedOwnerDecisions, string): void
     */
    private static function reviewAt(string $at, string $state): Closure
    {
        return static function (RecordedOwnerDecisions $owner, string $head) use ($at, $state): void {
            $owner->reviews = [];
            $owner->reviewed($state, $at, ['commit_id' => $head]);
        };
    }

    /**
     * @return Closure(RecordedOwnerDecisions, string): void
     */
    private static function approveCommentAt(string $at): Closure
    {
        return static fn (RecordedOwnerDecisions $owner, string $head) => $owner->commented(RecordedOwnerDecisions::OWNER, 'approve '.$head, $at);
    }

    /**
     * @return Closure(RecordedOwnerDecisions, string): void
     */
    private static function deletedComments(): Closure
    {
        return static function (RecordedOwnerDecisions $owner): void { $owner->comments = []; };
    }

    private static function lockFrom(string $artifact, string $source = 'https://example.invalid/tool.git'): string
    {
        return json_encode(['packages' => [['name' => 'acme/tool', 'version' => '1.0.0', 'source' => ['type' => 'git', 'url' => $source, 'reference' => str_repeat('1', 40)], 'dist' => ['type' => 'zip', 'url' => $artifact]]], 'packages-dev' => []], JSON_THROW_ON_ERROR);
    }

    private function push(string $path, string $content): void
    {
        $this->head = $this->scenario->commitOn('intakt/task', $path, $content);
        $this->scenario->fetchIntoTheMirror('intakt/task');
        $this->pull->pushed($this->head);
    }

    // Answered on an earlier head, because only a carried approval lets a verdict still raise a request.
    private function laterReviewOfAHeadPublishedAsAnswered(): ReviewWithReviewer
    {
        $this->openPullOf('bin/check');
        $this->pull->ciConclusion = null;
        $this->passAt('+0 minutes');
        $this->pull->owner->reviewed('APPROVED', '2026-11-25T10:04:00Z', ['commit_id' => $this->head]);
        $this->passAt('+10 minutes');
        $this->push('src/Thing.php', "reworked\n");
        $this->passAt('+20 minutes');
        $this->reviewed(self::neutral());
        $this->passAt('+30 minutes');

        return $this->started()[1][0] ?? self::fail('The second review sends its reviewers.');
    }

    // Many short paths, because a part that ends a few hundred bytes later then holds another path.
    /**
     * @return list<string>
     */
    private function openPullOfPathsForTwoParts(): array
    {
        $paths = array_map(static fn (int $number): string => sprintf('bin/check/%s%03d', str_repeat('a', 180), $number), range(1, 330));
        foreach ($paths as $path) {
            new Filesystem()->dumpFile($this->scenario->work->path.'/'.$path, "changed\n");
        }
        $this->openPullOf($paths[0]);

        return $paths;
    }

    // Found by the marker and not the heading, because a question about a decision has the same heading.
    /**
     * @return list<string>
     */
    private function requestParts(): array
    {
        return array_values(array_filter($this->pull->conversation->comments, static fn (string $comment): bool => str_contains($comment, '<!-- intakt-owner-ask: ')));
    }

    // The differences alone, because a failure would otherwise print every path.
    /**
     * @param list<string> $paths
     * @param list<string> $parts
     */
    private static function assertEachPathIsNamedOnce(array $paths, array $parts): void
    {
        preg_match_all('#<code>(bin/check/[^<]+)</code>#', implode("\n", $parts), $named);

        self::assertSame([count($paths), []], [count($named[1]), array_values(array_diff($paths, $named[1]))]);
    }

    private function requestAfterTheReason(string $reason): string
    {
        $this->openPullOf('bin/check');
        $this->pull->ciConclusion = null;
        $this->passAt('+0 minutes');
        [, $reviewers] = $this->started();
        $this->arrives($reviewers[0], new VerdictPerRole(otherwise: self::judged(ProtectedClass::Loosens, $reason)));

        return $this->lastAsk();
    }

    private function lastAsk(): string
    {
        return array_last(array_filter($this->pull->conversation->comments, static fn (string $comment): bool => str_starts_with($comment, '**Waiting for the owner**'))) ?? '';
    }

    private function answerAtTheHead(): ?ProtectedAskState
    {
        return new WatchedHeads($this->fixture->ledger())->protectedAskStateAt('alpha', RecordedHandedOverPull::ADDRESS, $this->head);
    }

    /**
     * @return list<?string>
     */
    private function shownPaths(): array
    {
        $decisions = new WatchedHeads($this->fixture->ledger())->ownerDecisionsReadAt(new ListedHead('alpha', RecordedHandedOverPull::ADDRESS, $this->head)) ?? [];

        return array_merge(...array_map(static fn (PayloadFields $decision): array => array_map(static fn (PayloadFields $path): ?string => $path->text('path'), $decision->each('paths')), $decisions));
    }

    // Asked on the first head and approved there while CI runs, so only the decision can carry it on.
    private function openedWithAnApprovedFloor(string $path = 'gates/rule'): string
    {
        $this->openPullOf($path);
        $this->pull->ciConclusion = null;
        $this->passAt('+0 minutes');
        self::reviewAt('2026-11-25T10:04:00Z', 'APPROVED')($this->pull->owner, $this->head);
        $this->passAt('+10 minutes');

        return $this->head;
    }

    // Committed with a file beside it, because a deletion, a rename or a mode has no content of its own to push.
    /**
     * @param Closure(string): void $change
     */
    private function pushOf(Closure $change): void
    {
        $this->scenario->work->checkout('intakt/task');
        $change($this->scenario->work->path);
        $this->head = $this->scenario->unsignedCommitOn('intakt/task', 'src/Thing.php', "reworked\n");
        $this->scenario->fetchIntoTheMirror('intakt/task');
        $this->pull->pushed($this->head);
    }

    private function openPullOf(string $path, string $content = "changed\n"): void
    {
        $this->openPullAt($this->scenario->branch('intakt/task', $path, $content));
    }

    private function openPullAt(string $head): void
    {
        $this->head = $head;
        $this->scenario->fetchIntoTheMirror('intakt/task');
        $this->pull = new RecordedHandedOverPull(new RecordedTrust($this->clock), $this->head);
        $this->pull->mainInHead = $this->scenario->tipOf('main');
        $container = self::getContainer();
        // The head's own terms scripted as unchanged, because the project names no work tree to read them from and a changed task would withdraw the review.
        $standing = new StandingQueryBus($this->fixture->identityFor(RoundFixture::TASK, $this->head), $this->entities());
        $standing->move = new HeadMove($this->move, new Paths());
        $container->set(StaleVerdicts::class, new StaleVerdicts($standing, $container->get('command.bus'), $container->get(StartedRounds::class), $container->get(WatcherLedger::class), $container->get(OpenFindingsWrites::class)));
    }

    // The watcher decides when a round starts and records it; only the boot and the checkout are scripted, because the project names no work tree to make them from. Before the first pass, because a service the container already made cannot be replaced.
    private function letTheWatcherStartRoundsOnGit(): void
    {
        $gate = self::createStub(HeadGate::class);
        $gate->method('admit')->willReturnArgument(1);
        self::getContainer()->set(BootGate::class, $gate);
        self::getContainer()->set(StartReviewAtHeadHandler::class, fn (StartReviewAtHead $command): QueuedRound => new QueuedRound($this->startedOnGit(RoundFixture::TASK), $this->scenario->work->path));
    }

    // No protected path in it, because the owner is then asked nothing and only the reviews and a send-back decide.
    private function openOrdinaryPull(): void
    {
        $this->move = HeadMoveKind::CleanMergeOfBase;
        $this->openPullOf('src/Thing.php');
        $this->pull->ciConclusion = null;
        $this->passAt('+0 minutes');
    }

    private static function flagging(Severity $severity): VerdictPerRole
    {
        return new VerdictPerRole(otherwise: new Verdict(Decision::Changes, [new Finding('N1', $severity, 'src/Thing.php', 1, null, 'The first line loses the order.', FixableBy::Developer, false, 'The task asks for the order.', null)], [], [])->provedBy(ApprovalProof::CheckoutRead));
    }

    // The round of the last push. The work tree stays on the branch while a round is judged, because the key of a P1 holds the file it names.
    private function reviewedOnEachPushOf(VerdictPerRole $vendor, string ...$contents): string
    {
        $last = '';
        foreach (array_values($contents) as $minutes => $content) {
            $this->push('src/Beside.php', $content."\n");
            $this->scenario->work->checkout('intakt/task');
            $last = $this->reviewedOnGit($vendor);
            $this->passAt('+'.$minutes.' minutes');
        }

        return $last;
    }

    // A second round on the head that is never judged: its queued verdict step is passed over, because it may end only after main was merged in.
    private function openedAgain(?VerdictPerRole $vendor): void
    {
        $sent = count($this->fixture->bus->messages);
        $this->startedOnGit(RoundFixture::TASK);
        if (!$vendor instanceof VerdictPerRole) {
            return;
        }

        foreach (array_slice($this->fixture->bus->messages, $sent) as $message) {
            $this->arrives($message, $vendor);
        }
        ++$this->judged;
    }

    // Against the old decisions, because fresh votes that say the same would not show who gave them.
    private function assertTheMergedHeadIsReviewedInFull(string ...$keptBefore): void
    {
        $vendor = new VerdictPerRole();

        $anew = $this->reviewedOnGit($vendor);

        self::assertSame([2, ['approve', 'approve'], array_values($keptBefore)], [$vendor->calls, array_column($this->votesAndClassesOf($anew), 0), $this->keptFrom()]);
    }

    private function approvedHeadBesideTheSameFileOnMain(): string
    {
        $reviewed = $this->reviewedHeadBesideTheSameFileOnMain(self::neutral());
        self::reviewAt('2026-11-25T10:14:00Z', 'APPROVED')($this->pull->owner, $this->head);
        $this->passAt('+15 minutes');

        return $reviewed;
    }

    // The file is on main first, because only then can both sides change it and git still merge them by itself.
    private function reviewedHeadBesideTheSameFileOnMain(VerdictPerRole $vendor): string
    {
        $this->move = HeadMoveKind::CleanMergeOfBase;
        $this->scenario->commitOn('main', 'bin/check', self::checkOf('first', 'last'));
        $this->scenario->updateMainInTheMirror();
        $this->openPullOf('bin/check', self::checkOf('changed', 'last'));
        $this->pull->ciConclusion = null;
        $this->passAt('+0 minutes');
        $reviewed = $this->reviewedOnGit($vendor);
        $this->pull->ciConclusion = 'success';
        $this->passAt('+10 minutes');

        return $reviewed;
    }

    private static function checkOf(string $first, string $last): string
    {
        return $first."\n".str_repeat("kept\n", 12).$last."\n";
    }

    // Every line that names one of the heads, because a second request, review or publication would show as one line more.
    /**
     * @param array<string, string> $heads
     *
     * @return list<string>
     */
    private function linesWithTheirHeads(array $heads): array
    {
        $lines = array_map(static fn (RecordedEvent $line): string => $line->event->kind->value.' '.array_search(PayloadFields::of($line)->text('head'), $heads, true), iterator_to_array($this->fixture->ledger()->readInOrder(), false));

        return array_values(array_filter($lines, static fn (string $line): bool => !str_ends_with($line, ' ')));
    }

    private function mainChangesTheSameFile(): void
    {
        $this->scenario->commitOn('main', 'bin/check', self::checkOf('first', 'changed on main'));
        $this->scenario->updateMainInTheMirror();
    }

    private function mergeMainAlone(): void
    {
        $this->mainChangesTheSameFile();
        $this->head = $this->scenario->mergeMainOn('intakt/task');
        $this->showTheMergedHead();
    }

    // The branch goes back to the head first, because the merge must not hold the one before it.
    private function mergeANewerMainInto(string $head): void
    {
        $this->scenario->commitOn('main', 'main.txt', "moved again\n");
        $this->scenario->updateMainInTheMirror();
        $this->scenario->work->checkout('intakt/task');
        $this->scenario->work->resetTo($head);
        $this->head = $this->scenario->mergeMainOn('intakt/task');
        $this->showTheMergedHead();
    }

    // With the head's edit in the file it renames, because git then carries that edit to the new name by itself.
    private function mainRenames(string $from, string $to): void
    {
        $this->scenario->work->checkout('main');
        new Filesystem()->mkdir(dirname($this->scenario->work->path.'/'.$to));
        new Filesystem()->rename($this->scenario->work->path.'/'.$from, $this->scenario->work->path.'/'.$to);
        $this->scenario->unsignedCommitOn('main', 'main.txt', "moved\n");
        $this->scenario->updateMainInTheMirror();
    }

    private function showTheMergedHead(): void
    {
        $this->scenario->fetchIntoTheMirror('intakt/task');
        $this->pull->mainInHead = $this->scenario->tipOf('main');
        $this->pull->pushed($this->head);
    }

    private static function rejecting(ProtectedClass $class): VerdictPerRole
    {
        return new VerdictPerRole(otherwise: new Verdict(
            Decision::Changes,
            [new Finding('N1', Severity::P2, 'bin/check', 1, null, 'The first line drops a check.', FixableBy::Developer, false, null, null)],
            [],
            [],
            protected: $class,
            protected_reason: 'It keeps the rest.',
        ));
    }

    private function reviewedOnGit(VerdictPerRole $vendor, string $task = RoundFixture::TASK): string
    {
        $roundId = $this->deliveredOnGit($vendor, $task);
        $this->judge($vendor);

        return $roundId;
    }

    private function deliveredOnGit(VerdictPerRole $vendor, string $task = RoundFixture::TASK): string
    {
        $sent = count($this->fixture->bus->messages);
        $roundId = $this->startedOnGit($task);
        $this->entities()->persist(new StartedRound('alpha', $this->listed(), $roundId));
        $this->entities()->flush();
        foreach (array_slice($this->fixture->bus->messages, $sent) as $message) {
            $this->arrives($message, $vendor);
        }

        return $roundId;
    }

    // On the work tree's own commits, because only git there can show that a head merges main and nothing else.
    private function startedOnGit(string $task): string
    {
        $like = $this->fixture->commandFor(RecordedHandedOverPull::ADDRESS, 2);
        $subject = new ReviewSubject('alpha', $this->scenario->work->path, $task, $this->scenario->work->diff($this->pull->mainInHead, $this->head));
        [$first, $second] = $like->panel->reviewers;
        $panel = new Panel([$first, new PanelReviewer(new ReviewerRole($this->secondRole, $second->role->prompt), $second->model, $second->budget)], $like->panel->quorum);
        $identity = new VerdictIdentity(new CommitRange(new CommitId($this->pull->mainInHead), new CommitId($this->head)), SampleIdentity::of($task, $panel, $this->head)->terms);

        return $this->fixture->startHandlerOn($this->fixture->bus)(new RunReviewRound(new ReviewTarget($subject, $identity), $panel, $like->round));
    }

    /**
     * @return array{?ProtectedAskState, int, list<string>}
     */
    private function passWithCi(?string $conclusion, string $later): array
    {
        $this->pull->ciConclusion = $conclusion;
        $this->passAt($later);

        return [$this->answerAtTheHead(), count($this->fixture->storedRounds()), $this->statuses()];
    }

    private function reviewersAnswer(int $before, VerdictPerRole $vendor): void
    {
        foreach (array_slice($this->fixture->bus->messages, $before) as $message) {
            $this->arrives($message, $vendor);
        }
        $this->judge($vendor);
    }

    // The watcher's own record, because it alone says which round the watcher started for the head.
    private function startedRoundAtTheHead(): string
    {
        return self::getContainer()->get(StartedRounds::class)->roundAt('alpha', $this->listed())?->roundId() ?? self::fail('The watcher started no round for the head.');
    }

    private function reviewCycles(): int
    {
        return $this->fixture->changeRequests()->completedCycles('alpha', RecordedHandedOverPull::ADDRESS);
    }

    /**
     * @return list<array{mixed, mixed}>
     */
    private function votesAndClassesOf(string $roundId): array
    {
        return array_map(static function (RoundReviewer $reviewer): array {
            $stored = (array) json_decode((string) $reviewer->verdictJson(), true, flags: JSON_THROW_ON_ERROR);

            return [$stored['verdict'] ?? null, $stored['protected'] ?? null];
        }, $this->fixture->round($roundId)->reviewers());
    }

    /**
     * @return list<string>
     */
    private function keptFrom(): array
    {
        return array_values(array_filter(array_map(static fn (RecordedEvent $line): ?string => PayloadFields::of($line)->text('kept_from'), iterator_to_array($this->fixture->ledger()->readOfKinds(LedgerEventKind::JudgeDone), false)), is_string(...)));
    }

    private static function neutral(): VerdictPerRole
    {
        return new VerdictPerRole(otherwise: self::judged(ProtectedClass::Neutral));
    }

    private static function judged(?ProtectedClass $class, string $reason = 'It drops a check.'): Verdict
    {
        return new Verdict(
            Decision::Approve,
            [],
            [],
            [],
            protected: $class,
            protected_reason: $class instanceof ProtectedClass ? $reason : null,
        );
    }

    // The watcher's own start of the round recorded with it, because a head without one would get a second review once its CI is green.
    private function reviewed(VerdictPerRole $vendor, ?QuorumPolicy $quorum = null): string
    {
        [$roundId, $reviewers] = $this->started($quorum);
        foreach ($reviewers as $message) {
            $this->fixture->deliver($message, $vendor);
        }
        $this->judge($vendor);

        return $roundId;
    }

    // Without delivering the reviewers, so a test can let their verdicts arrive one at a time.
    /**
     * @return array{string, list<ReviewWithReviewer>}
     */
    private function started(?QuorumPolicy $quorum = null): array
    {
        $sent = count($this->fixture->bus->messages);
        $roundId = $quorum instanceof QuorumPolicy ? $this->fixture->startAtHeadUnder(RecordedHandedOverPull::ADDRESS, $this->head, $quorum) : $this->fixture->startAtHead(RecordedHandedOverPull::ADDRESS, $this->head);
        if (0 === $this->entities()->getRepository(StartedRound::class)->count([])) {
            $this->entities()->persist(new StartedRound('alpha', $this->listed(), $roundId));
            $this->entities()->flush();
        }

        return [$roundId, array_slice($this->fixture->bus->messages, $sent)];
    }

    private static function loosening(): VerdictPerRole
    {
        return self::judgedAs(ProtectedClass::Loosens);
    }

    private static function judgedAs(?ProtectedClass $class): VerdictPerRole
    {
        return new VerdictPerRole(otherwise: self::judged($class));
    }

    // One reviewer's verdict and the worker's turn that follows, because the request goes out when the verdict arrives.
    private function arrives(ReviewWithReviewer $message, VerdictPerRole $vendor): void
    {
        $this->fixture->deliver($message, $vendor);
        $this->work();
    }

    // The message is not delivered again, because Messenger gives it up after its last try.
    private function arrivesWhileTheForgeRefusesComments(ReviewWithReviewer $message, VerdictPerRole $vendor): void
    {
        $this->pull->takesComments = false;
        $this->arrivesAndFails($message, $vendor);
        $this->pull->takesComments = true;
    }

    private function arrivesAndFails(ReviewWithReviewer $message, VerdictPerRole $vendor): void
    {
        $this->failsToDeliver(fn () => $this->arrives($message, $vendor));
    }

    /**
     * @param Closure(): void $delivery
     */
    private function failsToDeliver(Closure $delivery): void
    {
        try {
            $delivery();
            self::fail('The forge fails the request.');
        } catch (HandlerFailedException $failed) {
            self::assertInstanceOf(ForgeWriteFailed::class, $failed->getPrevious());
        }
    }

    // Taken off undelivered, because Messenger gives a message up after its last try.
    private function loseTheQueue(): void
    {
        $queue = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $queue);

        foreach ($queue->get() as $envelope) {
            $queue->ack($envelope);
        }
    }

    // Read from the ledger, because only its lines name the verdict and the head it judged.
    /**
     * @return list<array{string, ?string, string, string}>
     */
    private function verdictRequests(): array
    {
        $lines = array_map(PayloadFields::of(...), iterator_to_array($this->fixture->ledger()->readOfKinds(LedgerEventKind::OwnerAsked), false));

        return array_values(array_map(
            static fn (PayloadFields $line): array => [(string) $line->text('need'), $line->text('reviewer'), (string) $line->text('head'), (string) $line->text('round')],
            array_filter($lines, static fn (PayloadFields $line): bool => null !== $line->text('need')),
        ));
    }

    private function judge(VerdictPerRole $vendor): void
    {
        foreach (array_slice($this->fixture->judgings(), $this->judged) as $judging) {
            ++$this->judged;
            $this->fixture->judge($vendor)($judging);
        }
    }

    // A worker's turn, the watcher's pass and another turn, because the pass only queues what the worker publishes.
    private function passAt(string $later): void
    {
        $now = new MockClock(self::START)->now()->modify($later);
        $this->clock->pinAt($now->format(DATE_ATOM));
        // Moved each time, because GitHub moves it with each comment, review and label, and the watcher reads the owner's decision only then.
        $this->pull->updatedAt = $now->modify('-1 minute');
        new Filesystem()->dumpFile($this->install.'/recording.json', json_encode(['pulls' => [], 'workflow_runs' => [$this->pull->run()]], JSON_THROW_ON_ERROR));

        $this->work();
        self::getContainer()->get(WatchPullRequestsHandler::class)(new WatchPullRequests('alpha'));
        $this->work();
    }

    private function work(): void
    {
        $queue = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $queue);

        while ([] !== $waiting = [...$queue->get()]) {
            foreach ($waiting as $envelope) {
                $queue->ack($envelope);
                $message = $envelope->getMessage();
                if ($message instanceof PublishVerdict || $message instanceof PublishHandedOverChange || $message instanceof AskAboutVerdict) {
                    $this->deliver($message);
                }
            }
        }
    }

    // Marked as received, because the bus would only queue the message again.
    private function deliver(PublishVerdict|PublishHandedOverChange|AskAboutVerdict $message): void
    {
        self::getContainer()->get('command.bus')->dispatch($message, [new ReceivedStamp('async')]);
    }

    /**
     * @return list<string>
     */
    private function statuses(): array
    {
        return array_map(static fn (array $status): string => $status['state'].': '.$status['description'], $this->pull->statuses);
    }

    private function listed(): OpenChange
    {
        return new OpenChange(new ChangeId(RecordedHandedOverPull::ADDRESS), new CommitId($this->head), $this->pull->updatedAt);
    }

    private static function compiledContainers(): CompiledContainers
    {
        return CompiledContainers::beside(self::createKernel()->getCacheDir(), 'final-ask');
    }

    // GitHub's own adapters in place of the recordings the test environment lists heads and reads CI from, as an install wires them; before anything else is read, because a service the container already made cannot be replaced.
    private function answerFromRecordings(): void
    {
        $container = self::getContainer();
        $github = new MockHttpClient(fn (string $method, string $url, array $options) => $this->answerAboutTheHeldTask($method, $url, $options) ?? $this->pull->answer($method, $url, $options), 'https://api.github.com');
        $container->set('http_client', $github);
        $container->set('github.client', $github);
        $container->set(RecordedIssues::class, $container->get('intakt.test.issue_reads'));
        $container->set(PushedHeadSizing::class, new WithinTheSizeLimit());
        $container->set(ProtectedHeadsOfMirrors::class, new ProtectedHeadsOfMirrors(new ListProtectedChanges(new ChangedPaths(new HardenedGit())), $this->scenario->mirrors(), ['alpha' => self::PROTECTED_PATHS], ['alpha' => self::FLOORS]));
        $changed = new ChangedPaths(new HardenedGit());
        $container->set(DecisionHeadsOfMirrors::class, new DecisionHeadsOfMirrors(new ListProtectedChanges($changed), new DecideDependencyChange($changed, new RevisionFiles(new HardenedGit()), $container->get(Language::class)), $this->scenario->mirrors(), ['alpha' => self::PROTECTED_PATHS], ['alpha' => self::FLOORS]));
        $reads = $container->get(GitHubWatchReads::class);
        $container->set(FindChangedPullRequests::class, new FindChangedPullRequests($reads, $container->get(SeenListings::class), new NullLogger()));
        $container->set(FinalAskReadiness::class, new FinalAskReadiness($container->get(LaterRounds::class), $reads, $container->get(GitHubPullRequestBranches::class), new NullLogger()));
    }

    // The listing holds the issue while it is open, because GitHub lists open issues alone and Intakt tells a closed task by its absence.
    /**
     * @param array<mixed> $options
     */
    private function answerAboutTheHeldTask(string $method, string $url, array $options): ?ResponseInterface
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $open = ['number' => ScriptedIssue::NUMBER, 'title' => 'Deploy from CI', 'body' => '', 'labels' => [], 'user' => ['login' => RecordedOwnerDecisions::OWNER], 'updated_at' => '2026-11-25T09:00:00Z'];

        return match (true) {
            !$this->heldTask instanceof ScriptedIssue => null,
            '/repos/acme/widget/issues' === $path => new MockResponse(json_encode('open' === $this->heldTask->state ? [$open] : [], JSON_THROW_ON_ERROR)),
            '/graphql' === $path, str_starts_with($path, '/repos/acme/widget/issues/'.ScriptedIssue::NUMBER.'/') => $this->heldTask->answer($method, $url, $options),
            default => null,
        };
    }
}
