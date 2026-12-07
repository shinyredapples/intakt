<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Contract\HeadWait;
use Intakt\Core\Lanes\Domain\Branch;
use Intakt\Core\Lanes\Domain\BuildSlot;
use Intakt\Core\Lanes\Domain\BuildStart;
use Intakt\Core\Lanes\Domain\LaneTask;
use Intakt\Core\Lanes\Domain\LaneTaskState;
use Intakt\Core\Lanes\Domain\LaneTaskTransition;
use Intakt\Core\Lanes\Domain\ProjectsWithAShare;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\ReviewCap;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Domain\ShareStanding;
use Intakt\Core\Lanes\Domain\WeeklyStarts;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\BuildStarts;
use Intakt\Core\Lanes\Infrastructure\LaneTaskMarkingStore;
use Intakt\Core\Lanes\Infrastructure\LaneTasks;
use Intakt\Core\Lanes\Infrastructure\LaneTaskStateMachine;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\CapAdmission;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\Claim;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlot;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlotHandler;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FirstPick;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\ReviewCapAdmission;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\UrgentWork;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\Walk;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\WorkSource\Contract\NothingPicked;
use Intakt\Plugin\WorkSource\Contract\PassedOverTasks;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\TaskPriority;
use Intakt\Plugin\WorkSource\Contract\WorkPick;
use Intakt\Plugin\WorkSource\Contract\WorkQueue;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Uid\Uuid;

#[Group('persistence')]
#[CoversClass(ReviewCapAdmission::class)]
#[CoversClass(FillBuildSlotHandler::class)]
#[CoversClass(Claim::class)]
#[CoversClass(CapAdmission::class)]
#[CoversClass(UrgentWork::class)]
#[CoversClass(FirstPick::class)]
#[CoversClass(BuildSlots::class)]
#[CoversClass(BuildStarts::class)]
#[CoversClass(ReviewLaneHeads::class)]
#[UsesClass(ReviewCap::class)]
#[UsesClass(HeadWait::class)]
#[UsesClass(ReviewLaneHead::class)]
#[UsesClass(PushedHead::class)]
#[UsesClass(Walk::class)]
#[UsesClass(ProjectsWithAShare::class)]
#[UsesClass(Task::class)]
#[UsesClass(LaneTasks::class)]
#[UsesClass(BuildSlot::class)]
#[UsesClass(Branch::class)]
#[UsesClass(BuildStart::class)]
#[UsesClass(ShareStanding::class)]
#[UsesClass(WeeklyStarts::class)]
#[UsesClass(PassedOverTasks::class)]
#[UsesClass(FillBuildSlot::class)]
#[UsesClass(LaneTask::class)]
#[UsesClass(LaneTaskState::class)]
#[UsesClass(LaneTaskTransition::class)]
#[UsesClass(LaneTaskStateMachine::class)]
#[UsesClass(LaneTaskMarkingStore::class)]
final class FillBuildSlotReviewCapTest extends KernelTestCase
{
    private const string WEDNESDAY = '2026-12-02 10:00:00 UTC';

    private const string STAYS_FREE = 'A build slot stays free while the review cap is full.';

    private const string URGENT_ONLY = 'A build slot takes only urgent work while the review cap is full.';

    private BufferingLogger $log;

    public function testAFillAsksNoWorkSourceWhileTheReviewCapIsFullAndAnUrgentBuildRunsPastIt(): void
    {
        $this->queueFinished('beta', '1');
        $this->queueFinished('gamma', '2');
        $this->fill(1, $this->offering([$this->urgent(7)]), 2);
        $this->log->cleanLogs();
        $source = $this->createMock(WorkSource::class);
        $source->expects(self::never())->method('nextWork');

        $this->fill(2, $source, 2);

        self::assertSame([[7], 1], [$this->heldBySlots(), $this->buildStarts()]);
        self::assertSame([['info', self::STAYS_FREE, ['slot' => 2, 'review_cap' => 2, 'heads_in_flight' => 2]]], $this->log->cleanLogs());
    }

    public function testHeadsWaitingForCiDoNotHoldAFillAtTheReviewCap(): void
    {
        $this->queueFinished('alpha', '1');
        $this->queue('alpha', '2');
        $this->queue('beta', '3');

        $this->fill(1, $this->source(7), 2);

        self::assertSame([[7], 1, []], [$this->heldBySlots(), $this->buildStarts(), $this->log->cleanLogs()]);
    }

    public function testAnUrgentTaskStartsPastAFullReviewCapAndMarksItsClaim(): void
    {
        $this->queueFinished('alpha', '1');

        $this->fill(1, $this->offering([$this->urgent(7)]), 1);

        self::assertSame([[7], 1, 'building', [1]], [$this->heldBySlots(), $this->buildStarts(), $this->placeOf(7), $this->markedSlots()]);
        self::assertSame([['info', self::URGENT_ONLY, ['slot' => 1, 'review_cap' => 1, 'heads_in_flight' => 1]]], $this->log->cleanLogs());
    }

    public function testANormalTaskNeitherStartsNorGetsAStoredPlaceWhileTheReviewCapIsFull(): void
    {
        $this->queueFinished('alpha', '1');

        $this->fill(1, $this->offering([$this->normal(7)]), 1);

        self::assertSame([[], 0, 'unseen'], [$this->heldBySlots(), $this->buildStarts(), $this->placeOf(7)]);
        self::assertSame([['info', self::URGENT_ONLY, ['slot' => 1, 'review_cap' => 1, 'heads_in_flight' => 1]]], $this->log->cleanLogs());
    }

    public function testAnUrgentTaskBehindNormalWorkStartsPastAFullReviewCap(): void
    {
        $this->queueFinished('alpha', '1');

        $this->fill(1, $this->offering([$this->normal(7), $this->urgent(9)]), 1);

        self::assertSame([[9], 'unseen', [self::URGENT_ONLY]], [$this->heldBySlots(), $this->placeOf(7), array_column($this->log->cleanLogs(), 1)]);
    }

    // Decision 2 of #4498: a held task's pull request that could not be read makes the listing incomplete, and the normal rework ahead must not hide the urgent task behind it.
    public function testAnIncompleteListingStillFindsUrgentWorkBehindANormalReworkAndGivesTheReworkNoStoredPlace(): void
    {
        $this->queueFinished('alpha', '1');
        $rework = new Task(7, 'Task 7', 70, 'fix/seven', TaskPriority::Normal);

        $this->fill(1, $this->offering([$rework, $this->urgent(9)], queue: WorkQueue::incomplete()), 1);

        self::assertSame([[9], 1, 'unseen', [self::URGENT_ONLY]], [$this->heldBySlots(), $this->buildStarts(), $this->placeOf(7), array_column($this->log->cleanLogs(), 1)]);
    }

    // Decision 2 of 2026-12-07 on #4498: slot 2 already builds on the urgent rework's branch, so its claim is lost, and the normal rework picked next must not end the search.
    public function testAnIncompleteListingStillStartsTheUrgentNewTaskAfterAnUrgentReworkLosesItsClaimBeforeANormalRework(): void
    {
        $this->fill(2, $this->offering([new Task(5, 'Task 5', 50, 'fix/seven')]), 1);
        $this->queueFinished('alpha', '1');
        $this->log->cleanLogs();
        $tasks = [new Task(7, 'Task 7', 70, 'fix/seven', TaskPriority::Urgent), new Task(8, 'Task 8', 80, 'fix/eight'), $this->urgent(9)];

        $this->fill(1, $this->offering($tasks, queue: WorkQueue::incomplete()), 1);

        self::assertSame([[9, 5], [1], 'unseen', [self::URGENT_ONLY]], [$this->heldBySlots(), $this->markedSlots(), $this->placeOf(8), array_column($this->log->cleanLogs(), 1)]);
    }

    public function testASecondUrgentTaskWaitsWhileOneBuildPastTheReviewCapRuns(): void
    {
        $this->queueFinished('alpha', '1');
        $this->fill(1, $this->offering([$this->urgent(7)]), 1);
        $this->log->cleanLogs();

        $this->fill(2, $this->offering([$this->urgent(8)]), 1);

        self::assertSame([[7], 1, 'unseen'], [$this->heldBySlots(), $this->buildStarts(), $this->placeOf(8)]);
        self::assertSame([['info', self::STAYS_FREE, ['slot' => 2, 'review_cap' => 1, 'heads_in_flight' => 1]]], $this->log->cleanLogs());
    }

    // Forced order: slot 1's urgent build commits past the cap during slot 2's pick, after slot 2's walk read no mark, so only the check inside slot 2's claim can refuse it.
    public function testTwoSlotsFillingAtOnceAdmitOnlyOneUrgentBuildPastTheReviewCap(): void
    {
        $this->queueFinished('alpha', '1');
        $firstSlotFills = fn () => $this->fill(1, $this->offering([$this->urgent(7)]), 1);

        $this->fill(2, $this->offering([$this->urgent(8)], $firstSlotFills), 1);

        self::assertSame([[7], 1, 'waiting', [1]], [$this->heldBySlots(), $this->buildStarts(), $this->placeOf(8), $this->markedSlots()]);
        self::assertSame(['info', self::STAYS_FREE, ['slot' => 2, 'review_cap' => 1, 'heads_in_flight' => 1]], array_last($this->log->cleanLogs()));
    }

    // Decision 1 of #4498: the release before this one frees the marked slot and starts the same task on it again, writing nothing but its own statements, so a mark naming the task would match again.
    public function testTheNextUrgentTaskStillStartsPastTheCapAfterTheOlderReleaseClaimsTheMarkedSlotsTaskAgain(): void
    {
        $this->queueFinished('alpha', '1');
        $this->fill(1, $this->offering([$this->urgent(7)]), 1);

        $this->olderReleaseFreesAndStartsAgain(1, 7);
        $this->fill(2, $this->offering([$this->urgent(8)]), 1);

        self::assertSame([[7, 8], [1, 2], 'building'], [$this->heldBySlots(), $this->markedSlots(), $this->placeOf(8)]);
        self::assertSame([self::URGENT_ONLY, self::URGENT_ONLY], array_column($this->log->cleanLogs(), 1));
    }

    public function testTheNextUrgentTaskStartsPastTheCapOnceTheMarkedSlotIsReleased(): void
    {
        $this->queueFinished('alpha', '1');
        $this->fill(1, $this->offering([$this->urgent(7)]), 1);

        self::assertTrue(new BuildSlots($this->connection())->release(1, 'alpha', 7));
        $this->fill(2, $this->offering([$this->urgent(8)]), 1);

        self::assertSame([[8], [2], [self::URGENT_ONLY, self::URGENT_ONLY]], [$this->heldBySlots(), $this->markedSlots(), array_column($this->log->cleanLogs(), 1)]);
    }

    public function testARefusedFillIsAdmittedOnceAHeadLeavesTheReviewLane(): void
    {
        $this->queueFinished('alpha', '1');
        $this->fill(1, $this->source(7), 1);
        self::assertSame([[], 1], [$this->heldBySlots(), count($this->log->cleanLogs())]);

        self::assertTrue($this->heads()->takeForReview($this->queued('alpha', '1')));
        $this->fill(1, $this->source(7), 1);

        self::assertSame([[7], 1, 'building', [], []], [$this->heldBySlots(), $this->buildStarts(), $this->placeOf(7), $this->markedSlots(), $this->log->cleanLogs()]);
    }

    // The head's CI finishes inside the pick, after the walk's check admitted the fill and before the claim, because that is the gap a look at a queued head can land in.
    public function testAHeadWhoseCiFinishesBetweenTheWalkAndTheClaimRollsTheClaimBackWithNoBuildStart(): void
    {
        $this->queue('alpha', '1');
        $finishTheHead = fn () => $this->heads()->recordFinished($this->queued('alpha', '1'), new MockClock(self::WEDNESDAY)->now(), 1);

        $this->fill(1, $this->source(7, $finishTheHead), 1);

        self::assertSame([[], 0, 'waiting'], [$this->heldBySlots(), $this->buildStarts(), $this->placeOf(7)]);
        self::assertSame([['info', self::STAYS_FREE, ['slot' => 1, 'review_cap' => 1, 'heads_in_flight' => 1]], ['info', self::URGENT_ONLY, ['slot' => 1, 'review_cap' => 1, 'heads_in_flight' => 1]]], $this->log->cleanLogs());
    }

    // Forced order: the head's CI fills the cap during the normal pick, so the claim is refused, and the same fill walks again for urgent work only.
    public function testAFillWhoseNormalClaimTheCapRefusesStartsTheUrgentTaskBehindIt(): void
    {
        $this->queue('alpha', '1');
        $finishTheHead = fn () => $this->heads()->recordFinished($this->queued('alpha', '1'), new MockClock(self::WEDNESDAY)->now(), 1);

        $this->fill(1, $this->offering([$this->normal(7), $this->urgent(9)], $finishTheHead), 1);

        self::assertSame([[9], [1], 1], [$this->heldBySlots(), $this->markedSlots(), $this->buildStarts()]);
        self::assertSame([self::STAYS_FREE, self::URGENT_ONLY], array_column($this->log->cleanLogs(), 1));
    }

    // The other side of the count: a start committed after the mark ends it even when its id sorts before the marked one, because only the commit order is known.
    public function testASlotlessStartCommittedAfterTheMarkEndsItWhateverItsId(): void
    {
        $this->queueFinished('alpha', '1');
        $this->fill(1, $this->offering([$this->urgent(7)]), 1);
        $this->olderReleaseStarted(Uuid::fromString('00000000-0000-7000-8000-000000000000'));
        $this->log->cleanLogs();

        $this->fill(2, $this->offering([$this->urgent(8)]), 1);

        self::assertSame([[7, 8], 'building', [self::URGENT_ONLY]], [$this->heldBySlots(), $this->placeOf(8), array_column($this->log->cleanLogs(), 1)]);
    }

    // Forced order: another process made the earlier start's id in the same millisecond with random bits above the marked start's, so the id sorts after it although the start came first.
    public function testAnEarlierSlotlessStartWhoseIdSortsAfterTheMarkedOneLeavesTheMarkStanding(): void
    {
        $this->queueFinished('alpha', '1');
        $this->olderReleaseStarted(Uuid::fromString('ffffffff-ffff-7fff-bfff-ffffffffffff'));
        $this->fill(1, $this->offering([$this->urgent(7)]), 1);
        $this->log->cleanLogs();

        $this->fill(2, $this->offering([$this->urgent(8)]), 1);

        self::assertSame([[7], 'unseen', [self::STAYS_FREE]], [$this->heldBySlots(), $this->placeOf(8), array_column($this->log->cleanLogs(), 1)]);
        self::assertSame(1, $this->manager()->find(BuildSlot::class, 1)?->pastReviewCapSlotlessStarts());
    }

    public function testAnUrgentTaskWhoseHeadsCiFinishesBetweenTheWalkAndTheClaimStartsPastTheCap(): void
    {
        $this->queue('alpha', '1');
        $finishTheHead = fn () => $this->heads()->recordFinished($this->queued('alpha', '1'), new MockClock(self::WEDNESDAY)->now(), 1);

        $this->fill(1, $this->source(7, $finishTheHead, TaskPriority::Urgent), 1);

        self::assertSame([[7], [1], []], [$this->heldBySlots(), $this->markedSlots(), $this->log->cleanLogs()]);
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($this->manager())->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());
        $this->log = new BufferingLogger();
    }

    private function queueFinished(string $project, string $change): void
    {
        $this->queue($project, $change);
        $this->heads()->recordFinished($this->queued($project, $change), new MockClock(self::WEDNESDAY)->now(), 1);
    }

    private function urgent(int $number): Task
    {
        return new Task($number, 'Task '.$number, null, null, TaskPriority::Urgent);
    }

    /**
     * @param list<Task> $tasks
     */
    private function offering(array $tasks, ?Closure $duringThePick = null, ?WorkQueue $queue = null): WorkSource
    {
        $source = self::createStub(WorkSource::class);
        $source->method('queue')->willReturn($queue ?? WorkQueue::listed($tasks, []));
        $source->method('nextWork')->willReturnCallback(static function (string $project, mixed $worker, PassedOverTasks $passedOver) use ($tasks, &$duringThePick): WorkPick {
            if ($duringThePick instanceof Closure) {
                $hook = $duringThePick;
                $duringThePick = null;
                $hook();
            }

            $left = array_values(array_filter($tasks, static fn (Task $task): bool => !$passedOver->contains($task->number)));

            return [] === $left ? WorkPick::nothing(NothingPicked::NoTaskReady) : WorkPick::picked($left[0]);
        });

        return $source;
    }

    private function fill(int $slot, WorkSource $source, int $cap): void
    {
        new FillBuildSlotHandler(
            $source,
            new BuildSlots($this->connection()),
            new LaneTasks($this->manager()),
            new BuildStarts($this->manager()),
            $this->manager(),
            self::getContainer()->get('state_machine.lane_task'),
            2,
            ['alpha' => 100],
            new MockClock(self::WEDNESDAY),
            new ReviewCapAdmission($this->heads(), $cap, $this->log, new BuildSlots($this->connection())),
            new UrgentWork($source),
            HeadsInFlightChecks::off($source, ['alpha' => 100]),
        )(new FillBuildSlot('alpha', $slot));
    }

    private function normal(int $number): Task
    {
        return new Task($number, 'Task '.$number, null, null);
    }

    /**
     * @return list<mixed>
     */
    private function heldBySlots(): array
    {
        return $this->connection()->fetchFirstColumn('SELECT l.task FROM build_slot b JOIN lane_task l ON l.id = b.task ORDER BY b.number');
    }

    private function buildStarts(): int
    {
        $rows = $this->connection()->fetchOne('SELECT COUNT(*) FROM build_start');
        self::assertIsNumeric($rows);

        return (int) $rows;
    }

    private function placeOf(int $number): string
    {
        $this->manager()->clear();

        return $this->manager()->getRepository(LaneTask::class)->findOneBy(['task' => $number])?->place() ?? 'unseen';
    }

    /**
     * @return list<int>
     */
    private function markedSlots(): array
    {
        $this->manager()->clear();
        $slots = $this->manager()->getRepository(BuildSlot::class)->findBy([], ['number' => 'ASC']);

        return array_values(array_map(static fn (BuildSlot $slot): int => $slot->number(), array_filter($slots, static fn (BuildSlot $slot): bool => $slot->pastReviewCapStart() instanceof Uuid)));
    }

    // Copied from the release before this one, because the test must write exactly what that release writes: it knows neither the mark nor the slot of a start.
    private function olderReleaseFreesAndStartsAgain(int $slot, int $task): void
    {
        $this->connection()->executeStatement('UPDATE build_slot SET task = NULL, project = NULL, branch = NULL WHERE number = ?', [$slot]);
        $this->connection()->executeStatement(
            'UPDATE build_slot SET task = (SELECT l.id FROM lane_task l WHERE l.project = ? AND l.task = ?), project = ?, branch = ? WHERE number = ? AND task IS NULL',
            ['alpha', $task, 'alpha', 'issue/'.$task, $slot],
        );
        $this->olderReleaseStarted(Uuid::v7());
    }

    private function olderReleaseStarted(Uuid $id): void
    {
        $this->connection()->insert(
            'build_start',
            ['id' => $id, 'project' => 'alpha', 'started_at' => new MockClock(self::WEDNESDAY)->now()],
            ['id' => UuidType::NAME, 'started_at' => 'utc_datetime_immutable'],
        );
    }

    private function queue(string $project, string $change): void
    {
        $this->heads()->queue(new PushedHead($project, new ChangeId($change), new CommitId(str_repeat($change, 40))), new MockClock(self::WEDNESDAY)->now());
    }

    private function source(int $number, ?Closure $duringThePick = null, TaskPriority $priority = TaskPriority::Normal): WorkSource
    {
        return $this->offering([new Task($number, 'Task '.$number, null, null, $priority)], $duringThePick);
    }

    private function heads(): ReviewLaneHeads
    {
        return new ReviewLaneHeads($this->manager());
    }

    private function queued(string $project, string $change): ReviewLaneHead
    {
        $queued = $this->heads()->queued($project, new ChangeId($change));
        self::assertInstanceOf(ReviewLaneHead::class, $queued);

        return $queued;
    }

    private function connection(): Connection
    {
        return $this->manager()->getConnection();
    }

    private function manager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
