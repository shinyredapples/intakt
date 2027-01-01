<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubWorkSource;

use Closure;
use DateTimeImmutable;
use Doctrine\Common\EventManager;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Build\Contract\FinishedSplit;
use Intakt\Core\Build\Contract\FinishedSplits;
use Intakt\Core\Build\Contract\SentBackHeads;
use Intakt\Core\Build\Contract\UmbrellaTasks;
use Intakt\Core\Build\Infrastructure\RecordedSplitUmbrellas;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Watcher\Contract\EligibilityLabels;
use Intakt\Core\Watcher\Contract\ProjectEligibilityLabel;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Contract\BaseConflicts;
use Intakt\Plugin\GitHubForge\Contract\BranchPullRequest;
use Intakt\Plugin\GitHubForge\Contract\ConfiguredRepositories;
use Intakt\Plugin\GitHubForge\Contract\IssueCommentReads;
use Intakt\Plugin\GitHubForge\Contract\IssueHistories;
use Intakt\Plugin\GitHubForge\Contract\IssueHistory;
use Intakt\Plugin\GitHubForge\Contract\IssueListing;
use Intakt\Plugin\GitHubForge\Contract\IssueReads;
use Intakt\Plugin\GitHubForge\Contract\KeyedComment;
use Intakt\Plugin\GitHubForge\Contract\LabelApplication;
use Intakt\Plugin\GitHubForge\Contract\MilestoneReads;
use Intakt\Plugin\GitHubForge\Contract\OutgoingTextScan;
use Intakt\Plugin\GitHubForge\Contract\SteeringAccounts;
use Intakt\Plugin\GitHubForge\Contract\TaskParts;
use Intakt\Plugin\GitHubForge\Contract\TrustNotChecked;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubIssueHistories;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubIssueReads;
use Intakt\Plugin\GitHubWorkSource\Domain\HeldIssue;
use Intakt\Plugin\GitHubWorkSource\Domain\IntakePlan;
use Intakt\Plugin\GitHubWorkSource\Domain\IntakeRules;
use Intakt\Plugin\GitHubWorkSource\Domain\IntakeValidator;
use Intakt\Plugin\GitHubWorkSource\Domain\IssueReferences;
use Intakt\Plugin\GitHubWorkSource\Domain\ItemNotAsPlanned;
use Intakt\Plugin\GitHubWorkSource\Domain\ItemReading;
use Intakt\Plugin\GitHubWorkSource\Domain\ListingRows;
use Intakt\Plugin\GitHubWorkSource\Domain\QueuedIssue;
use Intakt\Plugin\GitHubWorkSource\Domain\QueueOrder;
use Intakt\Plugin\GitHubWorkSource\Domain\StoredIssue;
use Intakt\Plugin\GitHubWorkSource\Domain\SyncState;
use Intakt\Plugin\GitHubWorkSource\Domain\TaskBranchName;
use Intakt\Plugin\GitHubWorkSource\Domain\TaskFailure;
use Intakt\Plugin\GitHubWorkSource\Domain\Vouching;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\CompleteListing;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\FollowUpFiling;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\GitHubWorkSource;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\IntakeStore;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\KindsOfReworks;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\OpenWorkOfPlan;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\OwnerQueueListing;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\PullRequestsOfTasks;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\SteeringCheck;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\UmbrellaClosing;
use Intakt\Plugin\WorkSource\Contract\HeldTask;
use Intakt\Plugin\WorkSource\Contract\NothingPicked;
use Intakt\Plugin\WorkSource\Contract\PassedOverTasks;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\TaskNotQueued;
use Intakt\Plugin\WorkSource\Contract\TaskPriority;
use Intakt\Plugin\WorkSource\Contract\WorkerState;
use Intakt\Plugin\WorkSource\Contract\WorkPick;
use Intakt\Plugin\WorkSource\Contract\WorkQueue;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Plugin\GitHubForge\RecordedIssueApi;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\ErrorHandler\BufferingLogger;

#[Group('persistence')]
#[CoversClass(GitHubWorkSource::class)]
#[CoversClass(OwnerQueueListing::class)]
#[UsesClass(SteeringCheck::class)]
#[CoversClass(PullRequestsOfTasks::class)]
#[UsesClass(TaskBranchName::class)]
#[UsesClass(BranchPullRequest::class)]
#[UsesClass(CompleteListing::class)]
#[UsesClass(EligibilityLabels::class)]
#[UsesClass(ProjectEligibilityLabel::class)]
#[UsesClass(IntakeStore::class)]
#[UsesClass(StoredIssue::class)]
#[UsesClass(TaskFailure::class)]
#[UsesClass(IntakeRules::class)]
#[UsesClass(IntakePlan::class)]
#[UsesClass(HeldIssue::class)]
#[UsesClass(IssueReferences::class)]
#[UsesClass(ItemReading::class)]
#[UsesClass(ItemNotAsPlanned::class)]
#[UsesClass(IntakeValidator::class)]
#[UsesClass(ListingRows::class)]
#[UsesClass(QueuedIssue::class)]
#[UsesClass(QueueOrder::class)]
#[UsesClass(SyncState::class)]
#[UsesClass(Vouching::class)]
#[UsesClass(IssueListing::class)]
#[UsesClass(GitHubIssueReads::class)]
#[UsesClass(GitHubIssueHistories::class)]
#[UsesClass(WorkPick::class)]
#[UsesClass(PassedOverTasks::class)]
#[UsesClass(WorkQueue::class)]
#[UsesClass(Task::class)]
#[UsesClass(HeldTask::class)]
#[UsesClass(UmbrellaClosing::class)]
#[UsesClass(RecordedSplitUmbrellas::class)]
#[UsesClass(UmbrellaTasks::class)]
#[UsesClass(FinishedSplit::class)]
#[UsesClass(FinishedSplits::class)]
#[UsesClass(KeyedComment::class)]
final class GitHubWorkSourceTest extends KernelTestCase
{
    private IntakeStore $store;
    private RecordedIssueReads $reads;
    private RecordedPullRequestBranches $branches;
    private BufferingLogger $logger;
    private InMemoryLedger $ledger;
    private RecordedTaskCloses $closes;
    private string $editor = 'ana';
    /** @var array<int, string> */
    private array $editorOf = [];
    /** @var list<string> */
    private array $writers = ['ana', 'bea'];
    private string $labelApplier = 'ana';
    private string $eligibilityLabel = 'intakt';
    private ?ForgeReadFailed $historyFailure = null;
    private ?KindsOfReworks $kinds = null;
    private ?int $historyFailureOf = null;
    /** @var array<int, array<string, string>> */
    private array $appliersOf = [];
    /** @var ?list<string> */
    private ?array $appliedInOrder = null;
    /** @var array<int, string> */
    private array $editedBodies = [];
    /** @var list<string> */
    private array $asked = [];
    /** @var list<int> */
    private array $historiesRead = [];
    private ?Closure $duringHistory = null;
    private ?TrustNotChecked $accessFailure = null;

    public function testAWorkerThatWillNotTakeWorkMakesNoForgeCall(): void
    {
        $this->reads->lists([Issues::task(1)]);

        foreach ([WorkerState::NoFreeSlot, WorkerState::Paused, WorkerState::Draining, WorkerState::HeldByBudget] as $state) {
            $pick = $this->source()->nextWork('alpha', $state);

            self::assertSame(NothingPicked::WorkerNotTakingWork, $pick->nothing);
        }

        self::assertSame(0, $this->reads->listings);
        self::assertSame([], $this->historiesRead);
        self::assertSame([], $this->asked);
    }

    public function testAnUmbrellaWhosePartsAreAllClosedIsClosedOnThePickTickAndTheNextTaskIsPicked(): void
    {
        $this->finishedSplit(7, 201, 202);
        $this->reads->lists([Issues::task(7), Issues::task(30)]);

        $pick = $this->source()->nextWork('alpha', WorkerState::Free);

        self::assertEquals(new Task(30, 'Task 30', null, null), $pick->task);
        self::assertSame([7], array_column($this->closes->closed, 'number'));
        self::assertSame('All parts are closed (#201, #202), so this umbrella is closed.', $this->closes->closed[0]['comment']->body);
    }

    public function testNoUmbrellaIsClosedWhenTheListingCameBackShort(): void
    {
        $this->finishedSplit(7, 201, 202);
        $this->reads->lists([Issues::task(7)]);
        $this->historyFailure = new ForgeReadFailed('GitHub answered 502 to a read of the history.');

        $pick = $this->source()->nextWork('alpha', WorkerState::Free);

        self::assertSame(NothingPicked::ListingIncomplete, $pick->nothing);
        self::assertSame([], $this->closes->closed);
    }

    // By the rule the listing uses: a held task is still listed, a task without the label is not, and a short listing cannot say.
    public function testTheWorkSourceStillListsAReadyOrHeldTaskButNotOneWithoutItsLabel(): void
    {
        $this->reads->lists([Issues::task(7), Issues::task(8, ['intakt'], ['body' => 'Waits for #7']), Issues::task(9, [])]);
        $source = $this->source();

        // The update time of the listed revision, so the build reads no later one.
        $listed = new DateTimeImmutable('2026-11-10T10:00:00Z');
        self::assertEquals([$listed, $listed, false], [$source->stillLists('alpha', 7), $source->stillLists('alpha', 8), $source->stillLists('alpha', 9)]);

        $this->historyFailure = new ForgeReadFailed('GitHub answered 502 to a read of the history.');
        $this->reads->lists([Issues::task(10)]);

        self::assertNull($source->stillLists('alpha', 10));
    }

    public function testATaskWithAPullRequestOpenedAfterItsPickIsNoLongerListedForAFreshBuild(): void
    {
        $this->reads->lists([Issues::task(7)]);
        $source = $this->source();
        self::assertNull($source->nextWork('alpha', WorkerState::Free)->task?->reworkOf);
        $this->reads->lists([Issues::task(7), Issues::pullRequest(12, 'Closes #7')], 'W/"issues-2"');

        self::assertSame(12, $source->nextWork('alpha', WorkerState::Free)->task?->reworkOf);
        self::assertFalse($source->stillLists('alpha', 7));
    }

    public function testATaskFailedForGoodAfterItsPickIsNoLongerListed(): void
    {
        $this->reads->lists([Issues::task(7)]);
        $source = $this->source();
        self::assertSame(7, $source->nextWork('alpha', WorkerState::Free)->task?->number);
        $source->failedForGood('alpha', 7, 'failed after the claim');
        $this->reads->listsUnchanged();

        self::assertFalse($source->stillLists('alpha', 7));
    }

    // The pick's write-access check too, so a queued build of a task the pick now refuses starts nothing.
    public function testATaskWhoseLastEditorLostWriteAccessIsNoLongerListedForItsQueuedBuild(): void
    {
        $this->reads->lists([Issues::task(5, ['intakt'], ['author' => 'bea'])]);
        $source = $this->source();
        self::assertInstanceOf(DateTimeImmutable::class, $source->stillLists('alpha', 5));
        $this->writers = ['bea'];
        $this->reads->listsUnchanged();

        self::assertFalse($source->stillLists('alpha', 5));
    }

    public function testALabelANonWriterPutBackWhileTheBuildWaitedIsReadAgainByTheNextListing(): void
    {
        $this->reads->lists([Issues::task(5)]);
        $source = $this->source();
        self::assertInstanceOf(DateTimeImmutable::class, $source->stillLists('alpha', 5));
        $this->appliersOf = [5 => ['intakt' => 'triager']];
        $this->reads->listsUnchanged();
        self::assertNull($source->stillLists('alpha', 5));
        $this->reads->lists([Issues::task(5)]);

        self::assertFalse($source->stillLists('alpha', 5));
    }

    public function testTheTaskThatSortsFirstIsPickedAndIsAReworkWhenATrustedPullRequestClosesIt(): void
    {
        $this->reads->lists([Issues::task(7), Issues::task(8), Issues::pullRequest(12, 'Closes #8')]);

        $pick = $this->source()->nextWork('alpha', WorkerState::Free);

        self::assertEquals(new Task(8, 'Task 8', 12, 'chore/tidy-up'), $pick->task);
    }

    public function testAWaitOnTheSecondTrustedPullRequestOfATaskPicksThatTaskFirst(): void
    {
        $this->reads->lists([
            Issues::task(1),
            Issues::task(2),
            Issues::task(3, ['intakt'], with: ['body' => 'Waits for #52']),
            Issues::pullRequest(50, 'Closes #1'),
            Issues::pullRequest(51, 'Closes #2'),
            Issues::pullRequest(52, 'Closes #2'),
        ]);

        $pick = $this->source()->nextWork('alpha', WorkerState::Free);

        self::assertEquals(new Task(2, 'Task 2', 51, 'chore/tidy-up'), $pick->task);
    }

    public function testAWaitOnASecondPullRequestThatLostWriteAccessSinceTheListingNoLongerPutsItsTaskFirst(): void
    {
        $this->reads->lists([
            Issues::task(1),
            Issues::task(2),
            Issues::task(3, ['intakt'], with: ['body' => 'Waits for #52']),
            Issues::pullRequest(50, 'Closes #1'),
            Issues::pullRequest(51, 'Closes #2'),
            Issues::pullRequest(52, 'Closes #2', 'bea'),
        ]);
        $source = $this->source();
        self::assertSame(2, $source->queue('alpha')->ready()[0]->number);
        $this->writers = ['ana'];
        $this->reads->listsUnchanged();

        self::assertSame(1, $source->queue('alpha')->ready()[0]->number);
    }

    public function testAWaitOnASecondPullRequestOnlyOnTheBranchOfATaskPicksThatTaskFirst(): void
    {
        $this->reads->lists([
            Issues::task(1),
            Issues::task(2),
            Issues::task(3, ['intakt'], with: ['body' => 'Waits for #52']),
            Issues::pullRequest(50, 'Closes #1'),
            Issues::pullRequest(51, 'Closes #2'),
            Issues::pullRequest(52, 'Another try'),
        ]);
        $this->branches->branchOf = [52 => 'feat/2-another-try'];

        $pick = $this->source()->nextWork('alpha', WorkerState::Free);

        self::assertEquals(new Task(2, 'Task 2', 51, 'chore/tidy-up'), $pick->task);
    }

    public function testAWaitOnItsOwnPullRequestThatAlsoClosesAnotherTaskPicksByNumber(): void
    {
        $this->reads->lists([
            Issues::task(1),
            Issues::task(2),
            Issues::task(3, ['intakt'], with: ['body' => 'Waits for #52']),
            Issues::pullRequest(50, 'Closes #1'),
            Issues::pullRequest(51, 'Closes #2'),
            Issues::pullRequest(52, 'Closes #2, closes #3'),
        ]);

        $pick = $this->source()->nextWork('alpha', WorkerState::Free);

        self::assertEquals(new Task(1, 'Task 1', 50, 'chore/tidy-up'), $pick->task);
    }

    public function testATaskPassedOverIsSkippedWithoutAnyCheckAndTheNextOneIsPicked(): void
    {
        $this->reads->lists([Issues::task(7), Issues::task(8)]);
        $source = $this->source();
        $source->queue('alpha');
        $this->reads->listsUnchanged();
        $this->historiesRead = [];

        $pick = $source->nextWork('alpha', WorkerState::Free, new PassedOverTasks(7));

        self::assertEquals(new Task(8, 'Task 8', null, null), $pick->task);
        self::assertSame([8], $this->historiesRead);
    }

    public function testNothingIsPickedWhenEveryReadyTaskIsPassedOver(): void
    {
        $this->reads->lists([Issues::task(7), Issues::task(8)]);

        $pick = $this->source()->nextWork('alpha', WorkerState::Free, new PassedOverTasks(7, 8));

        self::assertSame(NothingPicked::NoTaskReady, $pick->nothing);
    }

    public function testAPassedOverTaskWhosePullRequestCannotBeRankedDoesNotHoldBackTheNextTask(): void
    {
        $this->reads->lists([Issues::task(7), Issues::task(8), Issues::pullRequest(12, 'Closes #7')]);
        $conflicts = self::createStub(BaseConflicts::class);
        $conflicts->method('conflictsWithBase')->willThrowException(new ForgeReadFailed('GitHub answered 404 to a read.'));
        $this->kinds = new KindsOfReworks(self::createStub(SentBackHeads::class), $conflicts);

        $pick = $this->source()->nextWork('alpha', WorkerState::Free, new PassedOverTasks(7));

        self::assertEquals(new Task(8, 'Task 8', null, null), $pick->task);
    }

    public function testAPullRequestThatCannotBeRankedEndsThePickAsAnIncompleteListing(): void
    {
        $this->reads->lists([Issues::task(7), Issues::task(8), Issues::pullRequest(12, 'Closes #7')]);
        $conflicts = self::createStub(BaseConflicts::class);
        $conflicts->method('conflictsWithBase')->willThrowException(new ForgeReadFailed('GitHub answered 404 to a read.'));
        $this->kinds = new KindsOfReworks(self::createStub(SentBackHeads::class), $conflicts);

        $pick = $this->source()->nextWork('alpha', WorkerState::Free);

        self::assertSame(NothingPicked::ListingIncomplete, $pick->nothing);
    }

    public function testATaskWhosePullRequestIsFoundOnlyByItsBranchIsPickedAsAReworkOfIt(): void
    {
        $this->branches->branchOf = [12 => 'feat/7-add-intake'];
        $this->reads->lists([Issues::task(7), Issues::task(8), Issues::pullRequest(12, 'No closing keyword here.')]);

        $pick = $this->source()->nextWork('alpha', WorkerState::Free);

        self::assertEquals(new Task(7, 'Task 7', 12, 'feat/7-add-intake'), $pick->task);
        self::assertSame(2, $this->branches->reads);
    }

    public function testAPullRequestOpenedOnTheBranchDuringTheSteeringCheckMakesTheTaskARework(): void
    {
        $this->reads->lists([Issues::task(7), Issues::pullRequest(12, 'No closing keyword here.')]);
        $source = $this->source();
        $source->queue('alpha');
        $this->reads->listsUnchanged();
        $this->duringHistory = function (): void {
            $this->branches->branchOf = [12 => 'feat/7-add-intake'];
        };

        $pick = $source->nextWork('alpha', WorkerState::Free);

        self::assertEquals(new Task(7, 'Task 7', 12, 'feat/7-add-intake'), $pick->task);
        self::assertNotSame([], $this->historiesRead);
    }

    public function testNoBranchIsReadWhenNoTaskIsReady(): void
    {
        $this->reads->lists([]);
        $this->branches->failure = new ForgeReadFailed('GitHub answered 502 to a read.');

        $pick = $this->source()->nextWork('alpha', WorkerState::Free);

        self::assertSame(NothingPicked::NoTaskReady, $pick->nothing);
        self::assertSame(0, $this->branches->reads);
    }

    public function testATaskWhosePullRequestIsFoundOnlyByItsBranchIsPickedBeforeAFreshTaskOfHigherPriority(): void
    {
        $this->branches->branchOf = [12 => 'feat/7-add-intake'];
        $this->reads->lists([Issues::task(7), Issues::task(8, ['intakt', 'priority:urgent']), Issues::pullRequest(12, 'No closing keyword here.')]);

        $pick = $this->source()->nextWork('alpha', WorkerState::Free);

        self::assertEquals(new Task(7, 'Task 7', 12, 'feat/7-add-intake'), $pick->task);
    }

    public function testATaskWhosePullRequestIsFoundOnlyByItsBranchIsQueuedBeforeAFreshTaskOfHigherPriority(): void
    {
        $this->branches->branchOf = [12 => 'feat/7-add-intake'];
        $this->reads->lists([Issues::task(7), Issues::task(8, ['intakt', 'priority:urgent']), Issues::pullRequest(12, 'No closing keyword here.')]);

        $queue = $this->source()->queue('alpha');

        self::assertEquals([new Task(7, 'Task 7', 12, 'feat/7-add-intake'), new Task(8, 'Task 8', null, null, TaskPriority::Urgent)], $queue->ready());
    }

    public function testAPickedTaskCarriesItsUrgentPriority(): void
    {
        $this->reads->lists([Issues::task(8, ['intakt', 'priority:urgent'])]);

        $pick = $this->source()->nextWork('alpha', WorkerState::Free);

        self::assertEquals(new Task(8, 'Task 8', null, null, TaskPriority::Urgent), $pick->task);
    }

    public function testATaskWhosePullRequestIsFoundOnlyByItsBranchIsQueuedAsAReworkOfIt(): void
    {
        $this->branches->branchOf = [12 => 'feat/8-add-intake'];
        $this->reads->lists([Issues::task(7), Issues::task(8, ['intakt'], ['body' => 'Waits for #7']), Issues::pullRequest(12, '')]);

        $queue = $this->source()->queue('alpha');

        self::assertEquals([new Task(7, 'Task 7', null, null)], $queue->ready());
        self::assertEquals([new HeldTask(new Task(8, 'Task 8', 12, 'feat/8-add-intake'), 'waits for #7')], $queue->held());
    }

    public function testATaskQueuedAgainAfterItsStoredRowIsRemovedIsQueuedAsAReworkOfItsPullRequestFoundByBranch(): void
    {
        $this->branches->branchOf = [12 => 'feat/7-add-intake'];
        $this->reads->lists([Issues::task(7), Issues::pullRequest(12, '')]);
        $source = $this->source();
        $source->queue('alpha');
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        $entities->remove($entities->find(StoredIssue::class, ['project' => 'alpha', 'number' => 7]) ?? self::fail('Task 7 was not stored.'));
        $entities->flush();
        $entities->clear();
        self::assertNull($entities->find(StoredIssue::class, ['project' => 'alpha', 'number' => 7]));
        $this->reads->lists([Issues::task(7), Issues::pullRequest(12, '')], 'W/"issues-2"');

        $queue = $source->queue('alpha');

        self::assertEquals([new Task(7, 'Task 7', 12, 'feat/7-add-intake')], $queue->ready());
        self::assertSame(2, $this->branches->reads);
    }

    public function testTheBranchesAreReadOnEveryQueueAndNeverRemembered(): void
    {
        $this->branches->branchOf = [12 => 'feat/7-add-intake'];
        $this->reads->lists([Issues::task(7), Issues::pullRequest(12, '')]);
        $source = $this->source();
        self::assertSame(12, $source->queue('alpha')->ready()[0]->reworkOf);
        $this->branches->branchOf = [];
        $this->reads->listsUnchanged();

        self::assertNull($source->queue('alpha')->ready()[0]->reworkOf);
        self::assertSame(2, $this->branches->reads);
    }

    public function testThePullRequestOfTheTaskIsTheLowestFoundByClosingKeywordOrByBranch(): void
    {
        $this->branches->branchOf = [10 => 'feat/7-first-try', 15 => 'feat/8-later-try'];
        $this->reads->lists([Issues::task(7), Issues::task(8), Issues::pullRequest(10, ''), Issues::pullRequest(12, 'Closes #7, closes #8'), Issues::pullRequest(15, '')]);

        $queue = $this->source()->queue('alpha');

        self::assertEquals([new Task(7, 'Task 7', 10, 'feat/7-first-try'), new Task(8, 'Task 8', 12, 'chore/tidy-up')], $queue->ready());
    }

    public function testAPullRequestOnABranchThatNamesAnotherTaskDoesNotMakeTheTaskARework(): void
    {
        $this->branches->branchOf = [12 => 'feat/70-add-intake'];
        $this->reads->lists([Issues::task(7), Issues::pullRequest(12, '')]);

        self::assertNull($this->source()->nextWork('alpha', WorkerState::Free)->task?->reworkOf);
    }

    public function testAPullRequestOnTheTaskBranchWhoseAuthorHasNoWriteAccessDoesNotMakeTheTaskARework(): void
    {
        $this->branches->branchOf = [11 => 'feat/7-from-a-stranger', 12 => 'feat/7-add-intake'];
        $this->reads->lists([Issues::task(7), Issues::pullRequest(11, '', 'mallory'), Issues::pullRequest(12, '')]);

        self::assertEquals(new Task(7, 'Task 7', 12, 'feat/7-add-intake'), $this->source()->nextWork('alpha', WorkerState::Free)->task);
        self::assertNotContains(11, $this->historiesRead);
    }

    public function testAPullRequestOnTheTaskBranchLastEditedByAnAccountWithoutWriteAccessDoesNotMakeTheTaskARework(): void
    {
        $this->editorOf = [12 => 'mallory'];
        $this->branches->branchOf = [12 => 'feat/7-add-intake'];
        $this->reads->lists([Issues::task(7), Issues::pullRequest(12, '')]);

        self::assertEquals(new Task(7, 'Task 7', null, null), $this->source()->nextWork('alpha', WorkerState::Free)->task);
    }

    public function testAPullRequestClosingTheTaskWhoseAuthorLostWriteAccessSinceTheListingDoesNotMakeTheTaskARework(): void
    {
        $this->reads->lists([Issues::task(7), Issues::pullRequest(12, 'Closes #7', 'bea')]);
        $source = $this->source();
        self::assertSame(12, $source->queue('alpha')->ready()[0]->reworkOf);
        $this->writers = ['ana'];
        $this->reads->listsUnchanged();

        self::assertNull($source->queue('alpha')->ready()[0]->reworkOf);
    }

    public function testASecondTrustedPullRequestClosingTheTaskMakesItAReworkWhenTheFirstLostWriteAccessSinceTheListing(): void
    {
        $this->reads->lists([Issues::task(7), Issues::pullRequest(12, 'Closes #7', 'bea'), Issues::pullRequest(13, 'Closes #7', 'ana')]);
        $source = $this->source();
        self::assertSame(12, $source->queue('alpha')->ready()[0]->reworkOf);
        $this->writers = ['ana'];
        $this->reads->listsUnchanged();

        self::assertSame(13, $source->queue('alpha')->ready()[0]->reworkOf);
    }

    public function testAPullRequestEditedToCloseAnotherTaskWhileTheBranchesAreReadPicksNothingThisTick(): void
    {
        $this->reads->lists([Issues::task(7), Issues::pullRequest(12, 'Closes #7', 'bea')]);
        $this->branches->during = function (): void {
            $this->editedBodies[12] = $this->branches->bodyOf[12] = 'Closes #8';
        };

        $pick = $this->source()->nextWork('alpha', WorkerState::Free);

        self::assertSame(NothingPicked::ListingIncomplete, $pick->nothing);
        self::assertSame('GitHub holds pull request #12 without the closing reference to #7 it was listed with, so the pull request of that task is not known until the next listing.', $this->onlyLog()['context']['reason'] ?? null);
    }

    // The update time has whole seconds, so the history read passes an edit made in the second of the branch listing: only its body differs from the one listed.
    public function testAPullRequestEditedInTheSecondOfTheBranchListingToCloseAnotherTaskShowsNoQueue(): void
    {
        $this->reads->lists([Issues::task(7), Issues::task(10), Issues::pullRequest(12, 'Closes #9', 'bea')]);
        $this->branches->bodyOf = [12 => 'Closes #10'];
        $this->branches->during = function (): void {
            $this->editedBodies[12] = 'Closes #7';
        };

        $queue = $this->source()->queue('alpha');

        self::assertFalse($queue->complete);
        self::assertSame([], $queue->ready());
        self::assertSame('GitHub changed the body of pull request #12 after the branch listing, so the tasks it closes are not known until the next listing.', $this->onlyLog()['context']['reason'] ?? null);
    }

    public function testAPullRequestOnTheTaskBranchEditedAfterTheBranchListingToCloseAnotherTaskShowsNoQueue(): void
    {
        $this->branches->branchOf = [12 => 'fix/8'];
        $this->branches->updatedAtOf = [12 => new DateTimeImmutable('2026-11-10T10:00:01Z')];
        $this->branches->bodyOf = [12 => 'Closes #10'];
        $this->reads->lists([Issues::task(7), Issues::task(8), Issues::pullRequest(12, 'Closes #9', 'bea')]);
        $this->branches->during = function (): void {
            $this->editedBodies[12] = 'Closes #7';
        };

        $queue = $this->source()->queue('alpha');

        self::assertFalse($queue->complete);
        self::assertSame('GitHub changed the body of pull request #12 after the branch listing, so the tasks it closes are not known until the next listing.', $this->onlyLog()['context']['reason'] ?? null);
    }

    public function testAPullRequestOnTheTaskBranchEditedToCloseAnotherTaskStillMakesTheTaskARework(): void
    {
        $this->branches->branchOf = [12 => 'fix/7-intake'];
        $this->reads->lists([Issues::task(7), Issues::pullRequest(12, 'Closes #7', 'bea')]);
        $this->branches->during = function (): void {
            $this->editedBodies[12] = $this->branches->bodyOf[12] = 'Closes #8';
        };

        self::assertEquals(new Task(7, 'Task 7', 12, 'fix/7-intake'), $this->source()->nextWork('alpha', WorkerState::Free)->task);
    }

    public function testAPullRequestEditedToCloseAnotherTaskByAnAccountWithoutWriteAccessCountsForNothing(): void
    {
        $this->reads->lists([Issues::task(7), Issues::pullRequest(12, 'Closes #7', 'bea')]);
        $this->branches->during = function (): void {
            $this->editedBodies[12] = 'Closes #8';
            $this->editorOf[12] = 'mallory';
        };

        self::assertEquals(new Task(7, 'Task 7', null, null), $this->source()->nextWork('alpha', WorkerState::Free)->task);
    }

    public function testAPullRequestEditedToCloseTheTaskWhileTheBranchesAreReadMakesTheTaskARework(): void
    {
        $this->reads->lists([Issues::task(7), Issues::pullRequest(12, 'Closes #8', 'bea')]);
        $this->branches->updatedAtOf = [12 => new DateTimeImmutable('2026-11-10T10:00:01Z')];
        $this->branches->during = function (): void {
            $this->editedBodies[12] = $this->branches->bodyOf[12] = 'Closes #7';
        };

        self::assertEquals(new Task(7, 'Task 7', 12, 'chore/tidy-up'), $this->source()->nextWork('alpha', WorkerState::Free)->task);
    }

    // The update time has whole seconds, so both reads show the same one: only the body the branch listing returns tells that the pull request closes the task now.
    public function testAPullRequestEditedToCloseTheTaskInTheSecondItWasListedInMakesTheTaskARework(): void
    {
        $this->reads->lists([Issues::task(7), Issues::pullRequest(12, 'Closes #8', 'bea')]);
        $this->branches->during = function (): void {
            $this->editedBodies[12] = $this->branches->bodyOf[12] = 'Closes #7';
        };

        self::assertEquals(new Task(7, 'Task 7', 12, 'chore/tidy-up'), $this->source()->nextWork('alpha', WorkerState::Free)->task);
    }

    public function testAPullRequestEditedInTheSecondItWasListedInToCloseAnotherTaskDoesNotMakeTheTaskARework(): void
    {
        $this->reads->lists([Issues::task(7), Issues::pullRequest(12, 'Closes #8', 'bea')]);
        $this->branches->during = function (): void {
            $this->editedBodies[12] = $this->branches->bodyOf[12] = 'Closes #9';
            $this->historiesRead = [];
        };

        self::assertEquals(new Task(7, 'Task 7', null, null), $this->source()->nextWork('alpha', WorkerState::Free)->task);
        self::assertNotContains(12, $this->historiesRead);
    }

    public function testAPullRequestEditedWhileTheBranchesAreReadToCloseNoTaskDoesNotMakeTheTaskARework(): void
    {
        $this->reads->lists([Issues::task(7), Issues::pullRequest(12, 'Closes #8', 'bea')]);
        $this->branches->updatedAtOf = [12 => new DateTimeImmutable('2026-11-10T10:00:01Z')];
        $this->branches->during = function (): void {
            $this->editedBodies[12] = $this->branches->bodyOf[12] = 'Refers to #7 without closing it.';
        };

        self::assertEquals(new Task(7, 'Task 7', null, null), $this->source()->nextWork('alpha', WorkerState::Free)->task);
    }

    public function testAPullRequestEditedToCloseTheTaskByAnAccountWithoutWriteAccessWhileTheBranchesAreReadCountsForNothing(): void
    {
        $this->reads->lists([Issues::task(7), Issues::pullRequest(12, 'Closes #8', 'bea')]);
        $this->branches->updatedAtOf = [12 => new DateTimeImmutable('2026-11-10T10:00:01Z')];
        $this->branches->during = function (): void {
            $this->editedBodies[12] = $this->branches->bodyOf[12] = 'Closes #7';
            $this->editorOf[12] = 'mallory';
        };

        self::assertEquals(new Task(7, 'Task 7', null, null), $this->source()->nextWork('alpha', WorkerState::Free)->task);
    }

    public function testAPullRequestEditedWhileTheBranchesAreReadHasItsHistoryReadOnceForAllTasks(): void
    {
        $this->reads->lists([Issues::task(7), Issues::task(8), Issues::pullRequest(12, 'Closes #9', 'bea')]);
        $this->branches->updatedAtOf = [12 => new DateTimeImmutable('2026-11-10T10:00:01Z')];
        $this->branches->during = function (): void {
            $this->editedBodies[12] = $this->branches->bodyOf[12] = 'Closes #7, closes #8';
            $this->historiesRead = [];
        };

        $queue = $this->source()->queue('alpha');

        self::assertSame([12, 12], array_map(static fn (Task $task): ?int => $task->reworkOf, $queue->ready()));
        self::assertSame([12], $this->historiesRead);
    }

    public function testATaskMarkedFailedWhileItsBranchesAreReadIsNeverPicked(): void
    {
        $this->reads->lists([Issues::task(7)]);
        $source = $this->source();
        $this->branches->during = static fn () => $source->failedForGood('alpha', 7, 'failed during the branch read');

        $pick = $source->nextWork('alpha', WorkerState::Free);

        self::assertSame(NothingPicked::NoTaskReady, $pick->nothing);
    }

    public function testABranchReadThatFailsPicksNothingThisTick(): void
    {
        $this->branches->failure = new ForgeReadFailed('GitHub answered 502 to a read.');
        $this->reads->lists([Issues::task(7)]);

        $pick = $this->source()->nextWork('alpha', WorkerState::Free);

        self::assertSame(NothingPicked::ListingIncomplete, $pick->nothing);
        $log = $this->onlyLog();
        self::assertSame('warning', $log['level']);
        self::assertSame('GitHub answered 502 to a read.', $log['context']['reason'] ?? null);
    }

    public function testTheOpenPullRequestsCountedLeaveOutDraftsAndCountThoseAPersonOpened(): void
    {
        $this->branches->drafts = [13];
        $this->reads->lists([Issues::task(7), Issues::pullRequest(12, 'Closes #7'), Issues::pullRequest(13, ''), Issues::pullRequest(14, '', 'someone-without-access')]);

        self::assertSame(2, $this->source()->openPullRequestCount('alpha'));
    }

    public function testAPersonsPullRequestOnATaskShapedBranchOfAnUnlabelledIssueIsCounted(): void
    {
        $this->branches->branchOf = [12 => 'fix/7-typo'];
        $this->reads->lists([Issues::task(7, []), Issues::pullRequest(12, '', 'someone-without-access')]);

        self::assertSame(1, $this->source()->openPullRequestCount('alpha'));
    }

    public function testAPullRequestForAnIssueLabelledIdeaIsCounted(): void
    {
        $this->branches->branchOf = [12 => 'feat/7'];
        $this->reads->lists([Issues::task(7, ['intakt', 'idea']), Issues::pullRequest(12, 'Closes #7')]);

        self::assertSame(1, $this->source()->openPullRequestCount('alpha'));
    }

    public function testADraftPullRequestIsNotCountedEvenOnTheBranchOfAnUnlabelledIssue(): void
    {
        $this->branches->branchOf = [12 => 'feat/7', 13 => 'feat/8'];
        $this->branches->drafts = [12];
        $this->reads->lists([Issues::task(7, []), Issues::task(8, []), Issues::pullRequest(12, ''), Issues::pullRequest(13, '')]);

        self::assertSame(1, $this->source()->openPullRequestCount('alpha'));
    }

    public function testNoOpenPullRequestCountsZero(): void
    {
        $this->reads->lists([Issues::task(7)]);

        self::assertSame(0, $this->source()->openPullRequestCount('alpha'));
    }

    public function testABranchReadThatFailsCountsNoOpenPullRequests(): void
    {
        $this->branches->failure = new ForgeReadFailed('GitHub answered 502 to a read.');
        $this->reads->lists([Issues::task(7), Issues::pullRequest(12, '')]);

        self::assertNull($this->source()->openPullRequestCount('alpha'));
        self::assertSame('GitHub answered 502 to a read.', $this->onlyLog()['context']['reason'] ?? null);
    }

    public function testAPullRequestTheBranchReadLeavesOutCountsNoOpenPullRequests(): void
    {
        $this->branches->leftOut = [12];
        $this->reads->lists([Issues::task(7), Issues::pullRequest(12, '')]);

        self::assertNull($this->source()->openPullRequestCount('alpha'));
    }

    public function testAListingThatCameBackShortCountsNoOpenPullRequests(): void
    {
        $this->reads->lists([Issues::task(7), Issues::pullRequest(12, '')]);
        $this->historyFailure = new ForgeReadFailed('GitHub answered 502 to a read of the history.');

        self::assertNull($this->source()->openPullRequestCount('alpha'));
        self::assertSame(0, $this->branches->reads);
    }

    public function testABranchReadThatFailsShowsNoQueue(): void
    {
        $this->branches->failure = new ForgeReadFailed('GitHub answered 502 to a read.');
        $this->reads->lists([Issues::task(7)]);

        $queue = $this->source()->queue('alpha');

        self::assertFalse($queue->complete);
        self::assertSame('GitHub answered 502 to a read.', $this->onlyLog()['context']['reason'] ?? null);
    }

    public function testAPullRequestTheListingShowsOpenButTheBranchReadLeavesOutShowsNoQueue(): void
    {
        $this->branches->leftOut = [12];
        $this->reads->lists([Issues::task(7), Issues::pullRequest(12, '')]);

        $queue = $this->source()->queue('alpha');

        self::assertFalse($queue->complete);
        self::assertSame('GitHub did not list the branch of open pull request #12, which the listing of this tick shows open, so the pull requests by branch may be incomplete.', $this->onlyLog()['context']['reason'] ?? null);
    }

    public function testAHistoryOfThePullRequestOnTheTaskBranchThatFailsPicksNothingThisTick(): void
    {
        $this->branches->branchOf = [12 => 'feat/7-add-intake'];
        $this->reads->lists([Issues::task(7), Issues::pullRequest(12, '')]);
        $source = $this->source();
        $source->queue('alpha');
        $this->reads->listsUnchanged();
        $this->historyFailure = new ForgeReadFailed('GitHub updated #12 after it was listed.');
        $this->historyFailureOf = 12;
        $this->historiesRead = [];

        $pick = $source->nextWork('alpha', WorkerState::Free);

        self::assertSame(NothingPicked::ListingIncomplete, $pick->nothing);
        self::assertSame([12], $this->historiesRead);
        self::assertSame('GitHub updated #12 after it was listed.', $this->onlyLog()['context']['reason'] ?? null);
    }

    public function testAnUnreadablePullRequestOfAHeldTaskStillLetsAnUrgentTaskBePicked(): void
    {
        $source = $this->sourceWithAnUnreadablePullRequestOn('feat/10-held', ['intakt', 'priority:urgent']);

        $pick = $source->nextWork('alpha', WorkerState::Free);

        self::assertSame([8, false], [$pick->task?->number, $source->queue('alpha')->complete]);
    }

    public function testAnUnreadablePullRequestOfAHeldTaskOffersNoNormalTask(): void
    {
        $source = $this->sourceWithAnUnreadablePullRequestOn('feat/10-held', ['intakt']);

        self::assertSame(NothingPicked::ListingIncomplete, $source->nextWork('alpha', WorkerState::Free)->nothing);
    }

    public function testAnUnreadablePullRequestOfTheUrgentTaskItselfPicksNothing(): void
    {
        $source = $this->sourceWithAnUnreadablePullRequestOn('feat/8-urgent', ['intakt', 'priority:urgent']);

        self::assertSame(NothingPicked::ListingIncomplete, $source->nextWork('alpha', WorkerState::Free)->nothing);
    }

    // The branch listing still shows the empty body, so only the history read tells that pull request 12 closes the urgent task now.
    public function testAPullRequestOfAHeldTaskWhoseBodyNowClosesAnUrgentTaskLetsNoUrgentTaskBePicked(): void
    {
        $source = $this->sourceWithAnUnreadablePullRequestOn('feat/10-held', ['intakt', 'priority:urgent']);
        $this->historyFailure = null;
        $this->editedBodies[12] = 'Closes #8';

        self::assertSame(NothingPicked::ListingIncomplete, $source->nextWork('alpha', WorkerState::Free)->nothing);
    }

    // In forced order, because only a history that fails after the read for every open task saw the edit shows that a failed retry does not forget it.
    public function testAPullRequestSeenClosingAnUrgentTaskLetsNoUrgentTaskBePickedWhenItsHistoryCannotBeReadAgain(): void
    {
        $source = $this->sourceWithAnUnreadablePullRequestOn('feat/10-held', ['intakt', 'priority:urgent']);
        $this->historyFailure = null;
        $this->editedBodies[12] = 'Closes #8';
        $thirdRead = $this->branches->reads + 3;
        $this->branches->during = function () use ($thirdRead): void {
            if ($thirdRead === $this->branches->reads) {
                $this->historyFailure = new ForgeReadFailed('GitHub answered 502 to a read of the history.');
            }
        };

        self::assertSame(NothingPicked::ListingIncomplete, $source->nextWork('alpha', WorkerState::Free)->nothing);
    }

    // In forced order, because only an edit between the urgent tasks' read and the next branch listing shows that the check compares with what the read found, not with the listed body.
    public function testAPullRequestEditedToCloseAnUrgentTaskAfterItsReadLetsNoUrgentTaskBePicked(): void
    {
        $this->branches->branchOf = [13 => 'feat/10-held'];
        $this->reads->lists([Issues::task(7), Issues::task(8, ['intakt', 'priority:urgent']), Issues::task(10, ['intakt'], ['body' => 'Waits for #7']), Issues::pullRequest(12, ''), Issues::pullRequest(13, '')]);
        $this->historyFailure = new ForgeReadFailed('GitHub answered 502 to a read of the history.');
        $this->historyFailureOf = 13;
        $this->branches->during = function (): void {
            if (3 === $this->branches->reads) {
                $this->editedBodies[12] = $this->branches->bodyOf[12] = 'Closes #8';
            }
        };

        self::assertSame(NothingPicked::ListingIncomplete, $this->source()->nextWork('alpha', WorkerState::Free)->nothing);
        self::assertStringContainsString('GitHub holds pull request #12 closing urgent task #8, which the read of the urgent tasks did not find', json_encode($this->logger->cleanLogs(), JSON_THROW_ON_ERROR));
    }

    public function testAnotherPullRequestWithItsListedBodyStillLetsAnUrgentTaskBePickedPastAnUnreadableOne(): void
    {
        $this->branches->branchOf = [12 => 'feat/10-held'];
        $this->reads->lists([Issues::task(7), Issues::task(8, ['intakt', 'priority:urgent']), Issues::task(10, ['intakt'], ['body' => 'Waits for #7']), Issues::pullRequest(12, ''), Issues::pullRequest(14, 'Closes #7')]);
        $this->historyFailure = new ForgeReadFailed('GitHub answered 502 to a read of the history.');
        $this->historyFailureOf = 12;

        $pick = $this->source()->nextWork('alpha', WorkerState::Free);

        self::assertSame([8, true], [$pick->task?->number, in_array(14, $this->historiesRead, true)]);
    }

    public function testANormalReworkThatCannotBeRankedStillLetsAnUrgentTaskBePicked(): void
    {
        $this->reads->lists([Issues::task(7), Issues::task(8, ['intakt', 'priority:urgent']), Issues::pullRequest(12, 'Closes #7')]);
        $this->kinds = $this->kindsWhoseConflictReadFails();
        $source = $this->source();

        $pick = $source->nextWork('alpha', WorkerState::Free);

        self::assertSame([8, false], [$pick->task?->number, $source->queue('alpha')->complete]);
    }

    public function testThePriorityOfAListedTaskIsItsLabelAndNoneForATaskTheListingDoesNotHold(): void
    {
        $this->reads->lists([Issues::task(7), Issues::task(8, ['intakt', 'priority:urgent'])]);
        $tasks = $this->source()->forOwnerQueue();

        self::assertSame([TaskPriority::Normal, TaskPriority::Urgent, null], [$tasks->priorityOf('alpha', 7), $tasks->priorityOf('alpha', 8), $tasks->priorityOf('alpha', 9)]);
        self::assertSame(1, $this->reads->listings);
    }

    public function testTheOwnerQueueReadsOneListingPerProjectAndReadsAgainForTheNextDecision(): void
    {
        $this->reads->lists([Issues::task(7), Issues::task(8)]);
        $source = $this->source();
        $first = $source->forOwnerQueue();
        self::assertSame(0, $this->reads->listings);
        self::assertSame(TaskPriority::Normal, $first->priorityOf('alpha', 7));

        $this->reads->lists([Issues::task(7, ['intakt', 'priority:urgent'], ['updatedAt' => '2026-11-10T11:00:00Z'])]);
        self::assertSame(TaskPriority::Urgent, $first->priorityOf('beta', 7));
        self::assertTrue($first->hasEnded('beta', 8));
        self::assertFalse($first->hasEnded('alpha', 8));
        self::assertSame(2, $this->reads->listings);

        $next = $source->forOwnerQueue();
        self::assertTrue($next->hasEnded('alpha', 8));
        self::assertSame(TaskPriority::Urgent, $next->priorityOf('alpha', 7));
        self::assertSame(3, $this->reads->listings);
    }

    // The one without the label is open, because taking a label off settles nothing about a task's change.
    public function testATaskHasEndedOnceItIsClosedOrFailedForGood(): void
    {
        $this->reads->lists([Issues::task(7), Issues::task(8), Issues::task(9, [])]);
        $source = $this->source();
        $source->nextWork('alpha', WorkerState::Free);
        $source->failedForGood('alpha', 8, 'the build broke');

        $tasks = $source->forOwnerQueue();

        self::assertSame([7 => false, 8 => true, 9 => false, 10 => true], array_map(static fn (int $number): bool => $tasks->hasEnded('alpha', $number), [7 => 7, 8 => 8, 9 => 9, 10 => 10]));
    }

    public function testNoTaskHasEndedWhileTheListingComesBackShort(): void
    {
        $this->reads->lists([Issues::task(7)]);
        $this->historyFailure = new ForgeReadFailed('GitHub answered 502 to a read of the history.');

        $tasks = $this->source()->forOwnerQueue();

        self::assertFalse($tasks->hasEnded('alpha', 10));
        self::assertNull($tasks->priorityOf('alpha', 7));
        self::assertSame(1, $this->reads->listings);
    }

    public function testAnUrgentReworkThatCannotBeRankedPicksNothing(): void
    {
        $this->reads->lists([Issues::task(7), Issues::task(8, ['intakt', 'priority:urgent']), Issues::pullRequest(12, 'Closes #8')]);
        $this->kinds = $this->kindsWhoseConflictReadFails();

        self::assertSame(NothingPicked::ListingIncomplete, $this->source()->nextWork('alpha', WorkerState::Free)->nothing);
    }

    public function testAnIssueEditedByAnUntrustedAccountIsNotPickedUntilATrustedEditFollows(): void
    {
        $this->editor = 'mallory';
        $this->reads->lists([Issues::task(5)]);
        $source = $this->source();

        self::assertSame(NothingPicked::NoTaskReady, $source->nextWork('alpha', WorkerState::Free)->nothing);

        $this->editor = 'ana';
        $this->reads->lists([Issues::task(5, ['intakt'], ['updatedAt' => '2026-11-10T11:00:00Z'])], 'W/"issues-2"');

        self::assertSame(5, $source->nextWork('alpha', WorkerState::Free)->task?->number);
    }

    public function testWriteAccessOfTheAuthorAndTheLastEditorIsAskedAgainBeforeAPick(): void
    {
        $this->reads->lists([Issues::task(5, ['intakt'], ['author' => 'bea'])]);
        $source = $this->source();
        self::assertSame(5, $source->queue('alpha')->ready()[0]->number);
        $this->asked = [];
        $this->reads->listsUnchanged();

        self::assertSame(5, $source->nextWork('alpha', WorkerState::Free)->task?->number);
        self::assertSame(['bea', 'ana'], $this->asked);
    }

    public function testATaskWhoseLastEditorLostWriteAccessSinceItWasListedIsNotPicked(): void
    {
        $this->reads->lists([Issues::task(5, ['intakt'], ['author' => 'bea'])]);
        $source = $this->source();
        $source->queue('alpha');
        $this->writers = ['bea'];
        $this->reads->listsUnchanged();

        self::assertSame(NothingPicked::NoTaskReady, $source->nextWork('alpha', WorkerState::Free)->nothing);
    }

    public function testATaskWhoseAuthorLostWriteAccessSinceItWasListedIsNotPicked(): void
    {
        $this->reads->lists([Issues::task(5, ['intakt'], ['author' => 'bea'])]);
        $source = $this->source();
        $source->queue('alpha');
        $this->writers = ['ana'];
        $this->reads->listsUnchanged();

        self::assertSame(NothingPicked::NoTaskReady, $source->nextWork('alpha', WorkerState::Free)->nothing);
    }

    public function testAnIdeaLabelKeepsATaskWithTheEligibilityLabelFromBeingPicked(): void
    {
        $this->reads->lists([Issues::task(5, ['intakt', 'idea']), Issues::task(6)]);

        self::assertSame(6, $this->source()->nextWork('alpha', WorkerState::Free)->task?->number);
    }

    public function testAnEligibilityLabelAppliedByAnAccountWithoutWriteAccessIsNotPicked(): void
    {
        $this->labelApplier = 'mallory';
        $this->reads->lists([Issues::task(5)]);

        self::assertSame(NothingPicked::NoTaskReady, $this->source()->nextWork('alpha', WorkerState::Free)->nothing);
    }

    public function testAWaitAddedInTheSecondOfTheListingAfterThePlanKeepsTheTaskFromBeingPicked(): void
    {
        $this->reads->lists([Issues::task(5), Issues::task(6)]);
        $source = $this->source();
        self::assertSame(5, $source->queue('alpha')->ready()[0]->number);
        $this->reads->listsUnchanged();
        $this->editedBodies = [5 => 'Waits for #6'];

        $pick = $source->nextWork('alpha', WorkerState::Free);

        self::assertSame(NothingPicked::TrustNotChecked, $pick->nothing);
        self::assertSame('GitHub holds #5 with other labels, waits or closing references than it was planned with, so its history is not of the planned item.', $this->onlyLog()['context']['reason'] ?? null);
    }

    public function testATaskWhoseWaitChangedSinceThePlanIsReadAgainSoTheNextListingPicksTheTaskBehindIt(): void
    {
        $this->reads->lists([Issues::task(5), Issues::task(6)]);
        $source = $this->source();
        $source->queue('alpha');
        $this->reads->listsUnchanged();
        $this->editedBodies = [5 => 'Waits for #6'];
        self::assertSame(NothingPicked::TrustNotChecked, $source->nextWork('alpha', WorkerState::Free)->nothing);
        $this->logger->cleanLogs();
        $this->reads->lists([Issues::task(5, ['intakt'], ['body' => 'Waits for #6']), Issues::task(6)]);

        $pick = $source->nextWork('alpha', WorkerState::Free);

        self::assertSame(6, $pick->task?->number);
        self::assertSame([null, 'W/"issues-1"', null], $this->reads->validators);
    }

    public function testATaskWhoseLabelANonWriterPutBackIsHeldOnTheNextListingAndTheTaskBehindItIsPicked(): void
    {
        $this->reads->lists([Issues::task(5), Issues::task(6)]);
        $source = $this->source();
        $source->queue('alpha');
        $this->reads->listsUnchanged();
        $this->appliersOf = [5 => ['intakt' => 'triager']];
        self::assertSame(NothingPicked::TrustNotChecked, $source->nextWork('alpha', WorkerState::Free)->nothing);
        $this->logger->cleanLogs();
        $this->historiesRead = [];
        $this->reads->lists([Issues::task(5), Issues::task(6)]);

        $pick = $source->nextWork('alpha', WorkerState::Free);

        self::assertSame(6, $pick->task?->number);
        self::assertSame([5, 6], $this->historiesRead);
        self::assertSame([null, 'W/"issues-1"', null], $this->reads->validators);
    }

    public function testAWriterHoldingTheDatabaseWhenTheTickForgetsAChangedTaskIsLoggedAndPicksNothing(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'intake');
        $writer = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $file]);
        try {
            $this->store = $this->storeOnAFileThatRefusesBusyReads($file);
            $this->reads->lists([Issues::task(5), Issues::task(6)]);
            $source = $this->source();
            $source->queue('alpha');
            $this->reads->listsUnchanged();
            $this->appliersOf = [5 => ['intakt' => 'triager']];
            $this->duringHistory = static fn () => $writer->executeStatement('BEGIN EXCLUSIVE');

            $pick = $source->nextWork('alpha', WorkerState::Free);

            self::assertSame(NothingPicked::TrustNotChecked, $pick->nothing);
            self::assertSame([
                'The labels of #5 are no longer applied by the accounts with write access the plan counted, so it is not the planned item.',
                'Another writer holds the intake rows of project "alpha" and has not committed them.',
            ], $this->reasonsLogged());
        } finally {
            $writer->close();
            unlink($file);
        }
    }

    public function testAHistoryReadThatFailsAtThePickForgetsNothing(): void
    {
        $this->reads->lists([Issues::task(5), Issues::task(6)]);
        $source = $this->source();
        $source->queue('alpha');
        $this->historyFailure = new ForgeReadFailed('GitHub answered 502 to a read.');
        $this->reads->listsUnchanged();

        $pick = $source->nextWork('alpha', WorkerState::Free);

        $this->logger->cleanLogs();
        self::assertSame(NothingPicked::TrustNotChecked, $pick->nothing);
        self::assertSame('W/"issues-1"', $this->store->syncStateOf('alpha')->validator);
        self::assertTrue(array_first($this->store->issuesOf('alpha'))?->isVouched());
    }

    public function testATextRewordedWithoutAWaitOrClosingReferenceStillPicksTheTask(): void
    {
        $this->reads->lists([Issues::task(5), Issues::task(6)]);
        $source = $this->source();
        $source->queue('alpha');
        $this->reads->listsUnchanged();
        $this->editedBodies = [5 => 'The same task, said in other words.'];

        self::assertSame(5, $source->nextWork('alpha', WorkerState::Free)->task?->number);
    }

    public function testAnEligibilityLabelAppliedAgainWithoutWriteAccessInTheSecondOfTheListingPicksNothing(): void
    {
        $this->reads->lists([Issues::task(5), Issues::task(6)]);
        $source = $this->source();
        self::assertSame(5, $source->queue('alpha')->ready()[0]->number);
        $this->reads->listsUnchanged();
        $this->appliersOf = [5 => ['intakt' => 'triager']];

        $pick = $source->nextWork('alpha', WorkerState::Free);

        self::assertNull($pick->task);
        self::assertSame(NothingPicked::TrustNotChecked, $pick->nothing);
        self::assertSame('The labels of #5 are no longer applied by the accounts with write access the plan counted, so it is not the planned item.', $this->onlyLog()['context']['reason'] ?? null);
    }

    public function testAPriorityLabelAppliedAgainWithoutWriteAccessInTheSecondOfTheListingPicksNothing(): void
    {
        $this->reads->lists([Issues::task(5, ['intakt', 'priority:urgent']), Issues::task(6)]);
        $source = $this->source();
        self::assertSame(5, $source->queue('alpha')->ready()[0]->number);
        $this->reads->listsUnchanged();
        $this->appliersOf = [5 => ['priority:urgent' => 'triager']];

        $pick = $source->nextWork('alpha', WorkerState::Free);

        self::assertSame(NothingPicked::TrustNotChecked, $pick->nothing);
        self::assertSame('The labels of #5 are no longer applied by the accounts with write access the plan counted, so it is not the planned item.', $this->onlyLog()['context']['reason'] ?? null);
    }

    public function testTwoNonPriorityLabelsAppliedAgainInTheOtherOrderByAWriterStillPickTheTask(): void
    {
        $this->reads->lists([Issues::task(5, ['intakt', 'docs'])]);
        $source = $this->source();
        $source->queue('alpha');
        $this->reads->listsUnchanged();
        $this->appliedInOrder = ['docs', 'intakt'];

        self::assertSame(5, $source->nextWork('alpha', WorkerState::Free)->task?->number);
    }

    public function testPriorityLabelsAppliedAgainInTheOtherOrderByAWriterPickNothing(): void
    {
        $this->reads->lists([Issues::task(5, ['intakt', 'priority:low', 'priority:high']), Issues::task(6)]);
        $source = $this->source();
        self::assertSame(5, $source->queue('alpha')->ready()[0]->number);
        $this->reads->listsUnchanged();
        $this->appliedInOrder = ['intakt', 'priority:high', 'priority:low'];

        self::assertSame(NothingPicked::TrustNotChecked, $source->nextWork('alpha', WorkerState::Free)->nothing);
        self::assertSame('The labels of #5 are no longer applied by the accounts with write access the plan counted, so it is not the planned item.', $this->onlyLog()['context']['reason'] ?? null);
    }

    public function testALabelAppliedWithoutWriteAccessSinceBeforeTheListingDoesNotKeepTheTaskFromBeingPicked(): void
    {
        $this->appliersOf = [5 => ['docs' => 'triager']];
        $this->reads->lists([Issues::task(5, ['intakt', 'docs'])]);
        $source = $this->source();
        $source->queue('alpha');
        $this->reads->listsUnchanged();

        self::assertSame(5, $source->nextWork('alpha', WorkerState::Free)->task?->number);
    }

    public function testAWriterHoldingTheDatabaseWhenThePickReadsTheFailuresPicksNothingAndLogsTheReason(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'intake');
        $writer = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $file]);
        try {
            $this->store = $this->storeOnAFileThatRefusesBusyReads($file);
            $this->reads->lists([Issues::task(5)]);
            $source = $this->source();
            $source->queue('alpha');
            $this->reads->listsUnchanged();
            $this->duringHistory = static fn () => $writer->executeStatement('BEGIN EXCLUSIVE');

            $pick = $source->nextWork('alpha', WorkerState::Free);

            self::assertSame(NothingPicked::ListingIncomplete, $pick->nothing);
            self::assertSame('Another writer holds the intake rows of project "alpha" and has not committed them.', $this->onlyLog()['context']['reason'] ?? null);
        } finally {
            $writer->close();
            unlink($file);
        }
    }

    public function testATrustCheckThatFailsIsLoggedAsAFailedCheckAndPicksNothing(): void
    {
        $this->reads->lists([Issues::task(5), Issues::task(6)]);
        $source = $this->source();
        $source->queue('alpha');
        $this->accessFailure = TrustNotChecked::becauseGitHubRefused(502);
        $this->reads->listsUnchanged();

        $pick = $source->nextWork('alpha', WorkerState::Free);

        self::assertSame(NothingPicked::TrustNotChecked, $pick->nothing);
        $log = $this->onlyLog();
        self::assertSame('warning', $log['level']);
        self::assertStringContainsString('write-access check of task #{number}', $log['message']);
        self::assertSame(5, $log['context']['number'] ?? null);
        self::assertSame('GitHub refused the trust check with status 502.', $log['context']['reason'] ?? null);
    }

    public function testAHistoryReadThatFailsAtThePickIsLoggedAsAFailedCheckAndPicksNothing(): void
    {
        $this->reads->lists([Issues::task(5), Issues::task(6)]);
        $source = $this->source();
        $source->queue('alpha');
        $this->historyFailure = new ForgeReadFailed('GitHub answered 502 to a read.');
        $this->reads->listsUnchanged();

        $pick = $source->nextWork('alpha', WorkerState::Free);

        self::assertSame(NothingPicked::TrustNotChecked, $pick->nothing);
        self::assertSame('GitHub answered 502 to a read.', $this->onlyLog()['context']['reason'] ?? null);
    }

    public function testATaskThatWaitsForAnOpenIssueIsHeldAndTheIssueItWaitsForIsPicked(): void
    {
        $this->reads->lists([Issues::task(3), Issues::task(10, ['intakt'], ['body' => 'Waits for #3'])]);
        $source = $this->source();

        $queue = $source->queue('alpha');

        self::assertSame([3], array_map(static fn (Task $task): int => $task->number, $queue->ready()));
        self::assertSame([[10, 'waits for #3']], array_map(static fn (HeldTask $held): array => [$held->task->number, $held->reason], $queue->held()));
        self::assertSame(3, $source->nextWork('alpha', WorkerState::Free)->task?->number);
    }

    public function testATaskCarryingOnlyTheLoopsLabelIsNeitherQueuedNorPicked(): void
    {
        $this->reads->lists([Issues::task(7, ['ready'])]);
        $source = $this->source();

        $queue = $source->queue('alpha');

        self::assertSame([[], []], [$queue->ready(), $queue->held()]);
        $this->reads->listsUnchanged();
        self::assertSame(NothingPicked::NoTaskReady, $source->nextWork('alpha', WorkerState::Free)->nothing);
    }

    public function testATaskCarryingTheLabelTheProjectNamesIsQueuedAndPicked(): void
    {
        $this->eligibilityLabel = 'build-me';
        $this->reads->lists([Issues::task(7, ['ready']), Issues::task(8, ['build-me'])]);
        $source = $this->source();

        $queue = $source->queue('alpha');

        self::assertSame([8], array_map(static fn (Task $task): int => $task->number, $queue->ready()));
        $this->reads->listsUnchanged();
        self::assertSame(8, $source->nextWork('alpha', WorkerState::Free)->task?->number);
    }

    public function testTheDependentOfATaskFailedForGoodIsHeldAndNotPicked(): void
    {
        $this->reads->lists([Issues::task(3), Issues::task(10, ['intakt'], ['body' => 'Waits for #3'])]);
        $source = $this->source();
        $source->queue('alpha');

        $source->failedForGood('alpha', 3, 'the build broke');
        $this->reads->listsUnchanged();
        $queue = $source->queue('alpha');

        self::assertSame([], $queue->ready());
        self::assertSame(['failed for good: the build broke', 'depends on #3, which failed for good: the build broke'], array_map(static fn (HeldTask $held): string => $held->reason, $queue->held()));
        $this->reads->listsUnchanged();
        self::assertSame(NothingPicked::NoTaskReady, $source->nextWork('alpha', WorkerState::Free)->nothing);
    }

    public function testATaskMarkedFailedBetweenTheListingAndThePickIsNeverPicked(): void
    {
        $this->reads->lists([Issues::task(5), Issues::task(6)]);
        $source = $this->source();
        $source->queue('alpha');
        $this->reads->listsUnchanged();
        $this->duringHistory = static fn () => $source->failedForGood('alpha', 5, 'failed meanwhile');

        $pick = $source->nextWork('alpha', WorkerState::Free);

        self::assertSame(6, $pick->task?->number);
        self::assertSame(['failed meanwhile'], array_values($this->store->failuresOf('alpha')));
    }

    public function testAFailureAnotherConnectionTriesToRecordWhileThePickReadsTheFailuresIsRefusedInsteadOfMissed(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'intake');
        $events = new EventManager();
        try {
            $writer = $this->storeOnAFileThatRefusesBusyReads($file);
            $this->store = $this->storeOnAFileInWalMode($file, $events);
            $this->reads->lists([Issues::task(5)]);
            $source = $this->source();
            $source->queue('alpha');
            $this->reads->listsUnchanged();
            $refused = null;
            $commit = static function () use ($writer, &$refused): void {
                try {
                    $writer->failForGood('alpha', 5, 'failed during the pick');
                    $refused = false;
                } catch (RetryableException) {
                    $refused = true;
                }
            };
            $this->duringHistory = static fn () => $events->addEventListener(Events::postLoad, new CommitOnValidatorLoad($commit));

            $pick = $source->nextWork('alpha', WorkerState::Free);

            self::assertTrue($refused);
            self::assertSame(5, $pick->task?->number);
            self::assertSame([], $this->store->failuresOf('alpha'));
        } finally {
            unlink($file);
        }
    }

    public function testATaskWhoseWaitedForPullRequestClosesATaskMarkedFailedBetweenTheListingAndThePickIsNeverPicked(): void
    {
        $task = Issues::task(5, ['intakt'], ['body' => 'Waits for #12']);
        $pullRequest = Issues::pullRequest(12, 'Closes #9');
        $this->reads->lists([$task, $pullRequest]);
        $source = $this->source();
        self::assertSame([5], array_map(static fn (Task $ready): int => $ready->number, $source->queue('alpha')->ready()));
        $this->reads->listsUnchanged();
        $this->duringHistory = function () use ($source, $task, $pullRequest): void {
            $this->reads->lists([$task, $pullRequest, Issues::task(9)], 'W/"issues-2"');
            $source->queue('alpha');
            $source->failedForGood('alpha', 9, 'failed meanwhile');
        };

        $pick = $source->nextWork('alpha', WorkerState::Free);

        self::assertSame(NothingPicked::NoTaskReady, $pick->nothing);
    }

    public function testMoreReadyIssuesThanOnePageHoldsPickTheIssueThatSortsFirstOnTheLastPage(): void
    {
        $api = new RecordedIssueApi();
        $api->pages = [1 => $this->page(2, 100), 2 => $this->page(1, 1)];
        $api->namingNext = [1];
        $api->stable = true;
        $api->graphql = $this->historyAnswer();

        $pick = $this->sourceOver($api->reads(), $api->histories())->nextWork('alpha', WorkerState::Free);

        self::assertSame(1, $pick->task?->number);
    }

    public function testALaterPageThatFailsPicksNothingAndLogsTheReason(): void
    {
        $api = new RecordedIssueApi();
        $api->pages = [1 => $this->page(2, 100), 2 => '502'];
        $api->namingNext = [1];
        $api->graphql = $this->historyAnswer();

        $pick = $this->sourceOver($api->reads(), $api->histories())->nextWork('alpha', WorkerState::Free);

        self::assertSame(NothingPicked::ListingIncomplete, $pick->nothing);
        self::assertSame('GitHub answered 502 to a read.', $this->onlyLog()['context']['reason'] ?? null);
    }

    public function testAQueueOverAListingThatCameBackShortIsIncomplete(): void
    {
        self::assertFalse($this->source()->queue('alpha')->complete);
    }

    public function testATaskThatIsNotInTheListingCannotBeMarkedFailed(): void
    {
        $this->expectException(TaskNotQueued::class);

        $this->source()->failedForGood('alpha', 99, 'no such task');
    }

    public function testAPullRequestInTheListingCannotBeMarkedFailed(): void
    {
        $this->reads->lists([Issues::task(1), Issues::pullRequest(12, 'Closes #1')]);
        $source = $this->source();
        $source->queue('alpha');

        $refused = null;
        try {
            $source->failedForGood('alpha', 12, 'not a task');
        } catch (TaskNotQueued $refused) {
        }

        self::assertInstanceOf(TaskNotQueued::class, $refused);
        self::assertSame([], $this->store->failuresOf('alpha'));
    }

    protected function setUp(): void
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        EmptyDatabase::rowsIn(self::getContainer());
        $this->store = new IntakeStore($entities);
        $this->reads = new RecordedIssueReads();
        $this->branches = new RecordedPullRequestBranches($this->reads);
        $this->logger = new BufferingLogger();
        $this->ledger = new InMemoryLedger();
        $this->closes = new RecordedTaskCloses();
    }

    protected function tearDown(): void
    {
        $this->logger->cleanLogs();
        parent::tearDown();
    }

    private function source(): GitHubWorkSource
    {
        $histories = self::createStub(IssueHistories::class);
        $histories->method('of')->willReturnCallback(function (string $project, int $number): IssueHistory {
            $this->historiesRead[] = $number;
            $during = $this->duringHistory;
            $this->duringHistory = null;
            if ($during instanceof Closure) {
                $during();
            }

            if ($this->historyFailure instanceof ForgeReadFailed && in_array($this->historyFailureOf, [null, $number], true)) {
                throw $this->historyFailure;
            }

            $listed = $this->reads->lastListed[$number];

            return new IssueHistory($this->editorOf[$number] ?? $this->editor, array_map(fn (string $label): LabelApplication => new LabelApplication($label, $this->appliersOf[$number][$label] ?? $this->labelApplier), $this->appliedInOrder ?? [...$listed->labels]), $this->editedBodies[$number] ?? $listed->body, $listed->labels);
        });

        return $this->sourceOver($this->reads, $histories);
    }

    // Task 10 waits for task 7, so it is held; pull request 12 on the given branch becomes unreadable after the first listing.
    /**
     * @param list<string> $labelsOfEight
     */
    private function sourceWithAnUnreadablePullRequestOn(string $branch, array $labelsOfEight): GitHubWorkSource
    {
        $this->branches->branchOf = [12 => $branch];
        $this->reads->lists([Issues::task(7), Issues::task(8, $labelsOfEight), Issues::task(10, ['intakt'], ['body' => 'Waits for #7']), Issues::pullRequest(12, '')]);
        $source = $this->source();
        self::assertSame([10], array_map(static fn (HeldTask $held): int => $held->task->number, $source->queue('alpha')->held()));
        $this->reads->listsUnchanged();
        $this->historyFailure = new ForgeReadFailed('GitHub answered 502 to a read of the history.');
        $this->historyFailureOf = 12;

        return $source;
    }

    private function kindsWhoseConflictReadFails(): KindsOfReworks
    {
        $conflicts = self::createStub(BaseConflicts::class);
        $conflicts->method('conflictsWithBase')->willThrowException(new ForgeReadFailed('GitHub answered 404 to a read.'));

        return new KindsOfReworks(self::createStub(SentBackHeads::class), $conflicts);
    }

    private function storeOnAFileThatRefusesBusyReads(string $file): IntakeStore
    {
        $shared = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $shared);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $file]);
        $connection->executeStatement('PRAGMA busy_timeout = 0');
        $manager = new EntityManager($connection, $shared->getConfiguration(), new EventManager());
        new SchemaTool($manager)->createSchema($manager->getMetadataFactory()->getAllMetadata());

        return new IntakeStore($manager);
    }

    /**
     * @return array{level: string, message: string, context: array<mixed>}
     */
    private function onlyLog(): array
    {
        $logs = $this->logger->cleanLogs();
        self::assertCount(1, $logs);
        $record = $logs[0];
        self::assertIsArray($record);
        [$level, $message, $context] = $record;
        self::assertIsString($level);
        self::assertIsString($message);
        self::assertIsArray($context);

        return ['level' => $level, 'message' => $message, 'context' => $context];
    }

    /**
     * @return list<mixed>
     */
    private function reasonsLogged(): array
    {
        return array_values(array_map(static fn (mixed $record): mixed => is_array($record) && is_array($record[2] ?? null) ? $record[2]['reason'] ?? null : null, $this->logger->cleanLogs()));
    }

    private function storeOnAFileInWalMode(string $file, EventManager $events): IntakeStore
    {
        $shared = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $shared);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $file]);
        $connection->executeQuery('PRAGMA journal_mode = WAL')->fetchOne();

        return new IntakeStore(new EntityManager($connection, $shared->getConfiguration(), $events));
    }

    private function page(int $from, int $count): string
    {
        $issues = array_map(static fn (int $number): array => [
            'number' => $number,
            'title' => 'Issue '.$number,
            'body' => '',
            'user' => ['login' => 'ana'],
            'labels' => [['name' => 'intakt']],
            'milestone' => null,
            'updated_at' => '2026-11-10T10:00:00Z',
        ], range($from, $from + $count - 1));

        return json_encode($issues, JSON_THROW_ON_ERROR);
    }

    private function historyAnswer(): string
    {
        $item = [
            '__typename' => 'Issue',
            'updatedAt' => '2026-11-10T10:00:00Z',
            'body' => '',
            'labels' => ['pageInfo' => ['hasNextPage' => false], 'nodes' => [['name' => 'intakt']]],
            'author' => ['__typename' => 'User', 'login' => 'ana'],
            'userContentEdits' => ['nodes' => []],
            'timelineItems' => ['pageInfo' => ['hasNextPage' => false], 'nodes' => [['__typename' => 'LabeledEvent', 'actor' => ['__typename' => 'User', 'login' => 'ana'], 'label' => ['name' => 'intakt']]]],
        ];

        return json_encode(['data' => ['repository' => ['issueOrPullRequest' => $item]]], JSON_THROW_ON_ERROR);
    }

    private function sourceOver(IssueReads $reads, IssueHistories $histories): GitHubWorkSource
    {
        $accounts = self::createStub(SteeringAccounts::class);
        $accounts->method('steers')->willReturnCallback(function (string $project, string $account): bool {
            $this->asked[] = $account;
            if ($this->accessFailure instanceof TrustNotChecked) {
                throw $this->accessFailure;
            }

            return in_array($account, $this->writers, true);
        });
        $umbrellas = new RecordedSplitUmbrellas($this->ledger);
        $listing = new CompleteListing($reads, $histories, $accounts, $this->store, new EligibilityLabels(new ProjectEligibilityLabel('alpha', $this->eligibilityLabel), new ProjectEligibilityLabel('beta', $this->eligibilityLabel)), new IssueReferences(), $this->logger, $umbrellas);
        $parts = self::createStub(TaskParts::class);
        $parts->method('isFiledPartOf')->willReturn(true);

        $pullRequests = new PullRequestsOfTasks($this->branches, $histories, $accounts, new IssueReferences());
        $openWork = new OpenWorkOfPlan($histories, $accounts, new IssueReferences(), self::createStub(IssueCommentReads::class), self::createStub(MilestoneReads::class), $umbrellas, self::createStub(ConfiguredRepositories::class), $pullRequests);

        return new GitHubWorkSource($listing, new SteeringCheck($histories, $accounts, new IssueReferences()), $this->store, $pullRequests, $openWork, $this->logger, new UmbrellaClosing($umbrellas, $parts, $this->closes, $this->logger), $this->kinds ?? ChangesOfRecordedBranches::kindsOf(), new FollowUpFiling($parts, self::createStub(OutgoingTextScan::class)));
    }

    private function finishedSplit(int $umbrella, int ...$parts): void
    {
        $payload = json_encode(['project' => 'alpha', 'task' => (string) $umbrella, 'run' => 'r1', 'parts' => $parts], JSON_THROW_ON_ERROR);
        $this->ledger->append(new LedgerEvent(LedgerEventKind::TaskSplitPlanned, $payload, 'split-'.$umbrella));
        $this->ledger->append(new LedgerEvent(LedgerEventKind::TaskSplit, $payload, 'split-'.$umbrella));
    }
}
