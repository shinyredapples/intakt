<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Contract\BuildStepOutcome;
use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Build\UseCase\HandOverTask\HandedOverTask;
use Intakt\Core\Build\UseCase\HandOverTask\HandOverTask;
use Intakt\Core\Build\UseCase\HandOverTask\KeyedHandOver;
use Intakt\Core\Build\UseCase\HandOverTask\TaskNotHandedOver;
use Intakt\Core\Build\UseCase\ReworkPullRequest\DueHandOvers;
use Intakt\Core\Build\UseCase\ReworkPullRequest\ReworkRequest;
use Intakt\Core\Build\UseCase\ReworkPullRequest\TaskOfChange;
use Intakt\Core\Dashboard\Domain\HandOverItem;
use Intakt\Core\Dashboard\Infrastructure\LedgerHandedOverTasks;
use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Plugin\GitHubForge\Contract\ConfiguredRepositories;
use Intakt\Plugin\GitHubForge\Contract\IssueReads;
use Intakt\Plugin\GitHubForge\Contract\KeyedComment;
use Intakt\Tests\Core\Build\ReadBackLedger;
use Intakt\Tests\Core\Build\UseCase\HandOverTask\PostedTaskLabels;
use Intakt\Tests\Core\Build\UseCase\SizeTask\PostedTaskComments;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[CoversClass(DueHandOvers::class)]
#[CoversClass(HandOverTask::class)]
#[CoversClass(HandedOverTask::class)]
#[UsesClass(KeyedHandOver::class)]
#[UsesClass(TaskNotHandedOver::class)]
#[UsesClass(TaskOfChange::class)]
#[UsesClass(ReworkRequest::class)]
#[UsesClass(LedgerHandedOverTasks::class)]
#[UsesClass(HandOverItem::class)]
#[UsesClass(ChangeAddress::class)]
#[UsesClass(Mentions::class)]
#[UsesClass(PayloadFields::class)]
#[UsesClass(OutcomeCause::class)]
#[UsesClass(BuildStep::class)]
#[UsesClass(BuildStepOutcome::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(LedgerEventKind::class)]
#[UsesClass(AppendResult::class)]
#[UsesClass(RecordedEvent::class)]
#[UsesClass(RecordedEvents::class)]
#[UsesClass(KeyedComment::class)]
final class DueHandOversTest extends TestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/9';

    private ReadBackLedger $ledger;
    private PostedTaskLabels $labels;
    private PostedTaskComments $comments;
    private HandOverTask $handOver;
    private ?string $repository = 'acme/widgets';

    // Kept as the reviewers' probe wrote it, because before the fix the old notice handed the rebuilt task over again, with a second label write, a second comment and a new item.
    public function testAnOldLimitNoticeDoesNotHandARebuiltTaskOverAgain(): void
    {
        $this->stoppedAtTheLimit();
        self::assertTrue($this->recover());
        $this->buildStepEnded('acme', '42');
        self::assertCount(0, new LedgerHandedOverTasks($this->ledger)->stillWaiting(), 'the item left with the new build');

        $again = $this->recover();

        self::assertSame([false, 1, 1, 0], [$again, count($this->comments->posted), count($this->labels->added), count(new LedgerHandedOverTasks($this->ledger)->stillWaiting())]);
    }

    public function testARebuiltTaskThatIsStoppedNowGetsExactlyOneNewHandOver(): void
    {
        $this->stoppedAtTheLimit();
        $this->recover();
        $this->buildStepEnded('acme', '42');

        $stoppedNow = $this->handOver->handOver($this->due()->stoppedNow());
        $stoppedAgain = $this->handOver->handOver($this->due()->stoppedNow());
        $recovered = $this->recover();

        self::assertSame([true, false, false, 2, 2, 1], [$stoppedNow, $stoppedAgain, $recovered, count($this->comments->posted), count($this->labels->added), count(new LedgerHandedOverTasks($this->ledger)->stillWaiting())]);
    }

    public function testAHandOverOfARebuiltTaskThatStoppedAfterItsRecordIsFinishedByTheRecovery(): void
    {
        $this->stoppedAtTheLimit();
        $this->recover();
        $this->buildStepEnded('acme', '42');
        $this->labels->failing = true;

        try {
            $this->handOver->handOver($this->due()->stoppedNow());
            self::fail('The label write must stop the hand-over.');
        } catch (TaskNotHandedOver) {
            $this->labels->failing = false;
        }

        self::assertTrue($this->recover());
        self::assertSame([2, 2], [count($this->comments->posted), count([...$this->ledger->readOfKind(LedgerEventKind::HandOverCompleted)])]);
    }

    public function testALimitNoticeNewerThanTheNewestBuildStepIsHandedOverBeforeAnyRecord(): void
    {
        $this->buildStepEnded('acme', '42');
        $this->stoppedAtTheLimit();

        self::assertTrue($this->recover());
        self::assertCount(1, $this->comments->posted);
    }

    public function testABuildStepOfAnotherTaskOrProjectAfterTheNoticeLeavesTheHandOverDue(): void
    {
        $this->stoppedAtTheLimit();
        $this->buildStepEnded('acme', '43');
        $this->buildStepEnded('beta', '42');

        self::assertTrue($this->recover());
    }

    // Because before the fix a project pointed at another repository labelled and commented on the unrelated issue 42 there.
    public function testALimitNoticeOfARepositoryTheProjectNoLongerPointsAtIsNotDue(): void
    {
        $this->stoppedAtTheLimit();
        $this->repository = 'acme/gadgets';

        self::assertNull($this->dueHandOvers()->of(new ReworkRequest('acme', 9)));
    }

    public function testALimitNoticeOfTheConfiguredRepositoryInAnotherSpellingIsDue(): void
    {
        $this->stoppedAtTheLimit();
        $this->repository = 'Acme/Widgets';

        self::assertSame(42, $this->due()->task);
    }

    public function testAProjectWithoutAConfiguredRepositoryKeepsItsLimitNoticeDue(): void
    {
        $this->stoppedAtTheLimit();
        $this->repository = null;

        self::assertSame(42, $this->due()->task);
    }

    public function testAPullRequestWithoutALimitNoticeOrOfAnotherProjectHasNoDueHandOver(): void
    {
        $this->stoppedAtTheLimit();
        $due = $this->dueHandOvers();

        self::assertSame([null, null], [$due->of(new ReworkRequest('acme', 8)), $due->of(new ReworkRequest('beta', 9))]);
    }

    public function testALimitNoticeWithoutABuildThatNamesItsTaskIsRefused(): void
    {
        $this->append(LedgerEventKind::TaskNeedsPerson, ['project' => 'acme', 'number' => '9', 'change' => self::PULL, 'head' => 'a1', 'reason' => 'run_limit_reached', 'cause' => 'review_cycles', 'runs' => '3']);

        $this->expectExceptionObject(TaskNotHandedOver::noTask(9));

        $this->dueHandOvers()->of(new ReworkRequest('acme', 9));
    }

    protected function setUp(): void
    {
        $this->ledger = new ReadBackLedger(new InMemoryLedger());
        $this->labels = new PostedTaskLabels();
        $this->comments = new PostedTaskComments();
        $this->handOver = new HandOverTask($this->ledger, $this->labels, $this->comments, new LockFactory(new InMemoryStore()));
    }

    // The pull request step first, because the notice names only the pull request and that step's row names its task.
    private function stoppedAtTheLimit(): void
    {
        $this->append(LedgerEventKind::BuildStepEnded, ['project' => 'acme', 'task' => '42', 'run' => 'r1', 'step' => 'pull_request', 'outcome' => 'passed', 'change' => self::PULL]);
        $this->append(LedgerEventKind::TaskNeedsPerson, ['project' => 'acme', 'number' => '9', 'change' => self::PULL, 'head' => 'a1', 'reason' => 'run_limit_reached', 'cause' => 'review_cycles', 'runs' => '3']);
    }

    // As the command does first on every request, because the finding was this path running before any decision.
    private function recover(): bool
    {
        return $this->handOver->handOver($this->due());
    }

    private function buildStepEnded(string $project, string $task): void
    {
        $this->append(LedgerEventKind::BuildStepEnded, ['project' => $project, 'task' => $task, 'run' => 'r2', 'step' => 'build_job', 'outcome' => 'passed']);
    }

    /**
     * @param array<string, string> $fields
     */
    private function append(LedgerEventKind $kind, array $fields): void
    {
        self::assertTrue($this->ledger->append(new LedgerEvent($kind, json_encode($fields, JSON_THROW_ON_ERROR)))->succeeded());
    }

    private function due(): HandedOverTask
    {
        $due = $this->dueHandOvers()->of(new ReworkRequest('acme', 9));
        self::assertInstanceOf(HandedOverTask::class, $due);

        return $due;
    }

    private function dueHandOvers(): DueHandOvers
    {
        $repositories = self::createStub(ConfiguredRepositories::class);
        $repositories->method('nameOf')->willReturn($this->repository);

        return new DueHandOvers($this->ledger, new TaskOfChange($this->ledger, self::createStub(IssueReads::class)), $repositories);
    }
}
