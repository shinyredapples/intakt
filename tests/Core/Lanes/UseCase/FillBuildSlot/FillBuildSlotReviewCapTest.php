<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Lanes\Contract\HeadWait;
use Intakt\Core\Lanes\Contract\SlotClaim;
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
use Intakt\Core\Lanes\UseCase\FillBuildSlot\ClaimedBuildQueue;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlot;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlotHandler;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\ReviewCapAdmission;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\RolledBackClaim;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\UrgentWork;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\Walk;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\WorkSource\Contract\NothingPicked;
use Intakt\Plugin\WorkSource\Contract\PassedOverTasks;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\TaskPriority;
use Intakt\Plugin\WorkSource\Contract\WorkerState;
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
#[CoversClass(CapAdmission::class)]
#[CoversClass(FillBuildSlotHandler::class)]
#[UsesClass(ClaimedBuildQueue::class)]
#[CoversClass(Claim::class)]
#[CoversClass(ReviewLaneHeads::class)]
#[CoversClass(UrgentWork::class)]
#[UsesClass(ReviewCap::class)]
#[UsesClass(HeadWait::class)]
#[UsesClass(ReviewLaneHead::class)]
#[UsesClass(PushedHead::class)]
#[UsesClass(Walk::class)]
#[UsesClass(ProjectsWithAShare::class)]
#[UsesClass(Task::class)]
#[UsesClass(BuildSlots::class)]
#[UsesClass(LaneTasks::class)]
#[UsesClass(BuildSlot::class)]
#[UsesClass(Branch::class)]
#[UsesClass(BuildStarts::class)]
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

    private BufferingLogger $log;

    private int $picks = 0;

    /** @var array<string, int> */
    private array $shares = ['alpha' => 100];

    public function testAFillWithOnlyNormalWorkStartsNothingWhileHeadsWithFinishedCiOfAnyProjectFillTheReviewCap(): void
    {
        $this->queueFinished('beta', '1');
        $this->queueFinished('gamma', '2');

        $this->fill(1, $this->source(7), 2);

        self::assertSame([[], 0, false], [$this->heldBySlots(), $this->buildStarts(), $this->marked()]);
        self::assertSame([['info', 'A build slot stays free while the review cap is full.', ['slot' => 1, 'review_cap' => 2, 'heads_in_flight' => 2]]], $this->log->cleanLogs());
    }

    public function testHeadsWaitingForCiDoNotHoldAFillAtTheReviewCap(): void
    {
        $this->queueFinished('alpha', '1');
        $this->queue('alpha', '2');
        $this->queue('beta', '3');

        $this->fill(1, $this->source(7), 2);

        self::assertSame([[7], 1, []], [$this->heldBySlots(), $this->buildStarts(), $this->log->cleanLogs()]);
    }

    public function testAnUrgentTaskStartsPastAFullReviewCapAndItsSlotIsMarked(): void
    {
        $this->queueFinished('alpha', '1');

        $this->fill(1, $this->source(7, priority: TaskPriority::Urgent), 1);

        self::assertSame([[7], 1, true, []], [$this->heldBySlots(), $this->buildStarts(), $this->marked(), $this->log->cleanLogs()]);
        self::assertSame($this->connection()->fetchOne('SELECT id FROM build_start'), $this->connection()->fetchOne('SELECT past_review_cap_start FROM build_slot WHERE number = 1'));
    }

    public function testASecondUrgentTaskWaitsWhileAMarkedBuildHoldsASlotPastTheReviewCap(): void
    {
        $this->shares = ['alpha' => 100, 'beta' => 100];
        $this->queueFinished('gamma', '1');
        $source = $this->sourceOf(['alpha' => [7, TaskPriority::Urgent], 'beta' => [8, TaskPriority::Urgent]]);

        $this->fill(1, $source, 1);
        $this->fill(2, $source, 1);

        self::assertSame([1, 1], [count($this->heldBySlots()), $this->buildStarts()]);
        self::assertSame([['info', 'A build slot stays free while the review cap is full.', ['slot' => 2, 'review_cap' => 1, 'heads_in_flight' => 1]]], $this->log->cleanLogs());
    }

    public function testANormalTaskStaysWaitingWhileTheReviewCapIsFullAndUrgentWorkStartsInItsPlace(): void
    {
        $this->shares = ['alpha' => 100, 'beta' => 100];
        $this->queueFinished('gamma', '1');

        $this->fill(1, $this->sourceOf(['alpha' => [7, TaskPriority::Normal], 'beta' => [8, TaskPriority::Urgent]]), 1);

        self::assertSame([[8], 1, true], [$this->heldBySlots(), $this->buildStarts(), $this->marked()]);
    }

    public function testTheNextUrgentTaskStartsPastTheReviewCapOnceTheMarkedBuildsSlotIsReleased(): void
    {
        $this->shares = ['alpha' => 100, 'beta' => 100];
        $this->queueFinished('gamma', '1');
        $this->fill(1, $this->sourceOf(['alpha' => [7, TaskPriority::Urgent]]), 1);

        self::assertTrue(new BuildSlots($this->connection())->release(1, 'alpha', 7));
        $this->fill(2, $this->sourceOf(['beta' => [8, TaskPriority::Urgent]]), 1);

        self::assertSame([[8], 2, true], [$this->heldBySlots(), $this->buildStarts(), $this->marked()]);
    }

    public function testTheSameTaskClaimedAgainOnTheMarkedSlotByTheOlderReleaseDoesNotBlockTheNextUrgentTask(): void
    {
        $this->shares = ['alpha' => 100, 'beta' => 100];
        $this->queueFinished('gamma', '1');
        $source = $this->sourceOf(['alpha' => [7, TaskPriority::Urgent]]);
        $this->fill(1, $source, 1);
        $this->claimAgainAsTheOlderRelease(1);

        self::assertFalse($this->marked());
        $this->fill(2, $this->sourceOf(['beta' => [8, TaskPriority::Urgent]]), 1);

        self::assertSame([2, 3], [count($this->heldBySlots()), $this->buildStarts()]);
    }

    public function testAClaimByTheOlderReleaseInAnotherSlotOfTheProjectEndsALiveMark(): void
    {
        $this->queueFinished('gamma', '1');
        $this->fill(1, $this->sourceOf(['alpha' => [7, TaskPriority::Urgent]]), 1);
        self::assertTrue($this->marked());

        new BuildStarts($this->manager())->record('alpha', new MockClock(self::WEDNESDAY)->now());

        self::assertFalse($this->marked());
    }

    public function testAStartOfThisReleaseInAnotherSlotLeavesTheMarkLive(): void
    {
        $this->queueFinished('gamma', '1');
        $this->fill(1, $this->sourceOf(['alpha' => [7, TaskPriority::Urgent]]), 1);

        new BuildStarts($this->manager())->record('alpha', new MockClock(self::WEDNESDAY)->now(), 2);

        self::assertTrue($this->marked());
    }

    public function testAHeadThatLeavesTheReviewLaneBetweenTheWalkAndTheClaimLetsTheNextWalkStartWithoutAMark(): void
    {
        $this->queueFinished('alpha', '1');
        $takeTheHead = fn () => $this->heads()->takeForReview($this->queued('alpha', '1'));

        $this->fill(1, $this->source(7, $takeTheHead, TaskPriority::Urgent), 1);

        self::assertSame([[7], 1, false, []], [$this->heldBySlots(), $this->buildStarts(), $this->marked(), $this->log->cleanLogs()]);
    }

    public function testARefusedFillIsAdmittedOnceAHeadLeavesTheReviewLane(): void
    {
        $this->queueFinished('alpha', '1');
        $this->fill(1, $this->source(7), 1);
        self::assertSame([[], 1], [$this->heldBySlots(), count($this->log->cleanLogs())]);

        self::assertTrue($this->heads()->takeForReview($this->queued('alpha', '1')));
        $this->fill(1, $this->source(7), 1);

        self::assertSame([[7], 1, 'building', []], [$this->heldBySlots(), $this->buildStarts(), $this->placeOf(7), $this->log->cleanLogs()]);
    }

    // The head's CI finishes inside the pick, after the walk's check admitted the fill and before the claim, because that is the gap a look at a queued head can land in.
    public function testAHeadWhoseCiFinishesBetweenTheWalkAndTheClaimRollsTheClaimBackWithNoBuildStart(): void
    {
        $this->queue('alpha', '1');
        $finishTheHead = fn () => $this->heads()->recordFinished($this->queued('alpha', '1'), new MockClock(self::WEDNESDAY)->now(), 1);

        $this->fill(1, $this->source(7, $finishTheHead), 1);

        self::assertSame([[], 0, 'waiting'], [$this->heldBySlots(), $this->buildStarts(), $this->placeOf(7)]);
        self::assertSame([['info', 'A build slot stays free while the review cap is full.', ['slot' => 1, 'review_cap' => 1, 'heads_in_flight' => 1]]], $this->log->cleanLogs());
    }

    // CI finishes inside the walk's pick, so the normal claim finds the cap full with no build past it, and the same fill must still look for urgent work.
    public function testANormalClaimRefusedBecauseCiFilledTheCapDuringThePickLetsTheSameFillStartUrgentWork(): void
    {
        $this->queue('alpha', '1');
        $picks = 0;
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(function () use (&$picks): WorkPick {
            if (1 === ++$picks) {
                $this->heads()->recordFinished($this->queued('alpha', '1'), new MockClock(self::WEDNESDAY)->now(), 1);

                return WorkPick::picked(new Task(7, 'Task 7', null, null, TaskPriority::Normal));
            }

            return WorkPick::picked(new Task(8, 'Task 8', null, null, TaskPriority::Urgent));
        });

        $this->fill(1, $source, 1);

        self::assertSame([[8], 1, true, []], [$this->heldBySlots(), $this->buildStarts(), $this->marked(), $this->log->cleanLogs()]);
    }

    // The head leaves the review lane inside the urgent-only walk's pick, so no claim reads the cap again, and the same fill must still start the normal work it passed over.
    public function testAnUrgentOnlyWalkThatFindsTheCapOpenAfterItStartsTheNormalWorkItPassedOver(): void
    {
        $this->queueFinished('alpha', '1');
        $takeTheHead = fn () => $this->heads()->takeForReview($this->queued('alpha', '1'));

        $this->fill(1, $this->source(7, $takeTheHead), 1);

        self::assertSame([[7], 1, false, []], [$this->heldBySlots(), $this->buildStarts(), $this->marked(), $this->log->cleanLogs()]);
    }

    // The first fill runs inside the second fill's pick, because only there do both walks read the cap with no mark and the second claim comes after the first commit.
    public function testAnUrgentClaimWhoseWalkSawNoMarkHonorsTheMarkAnotherClaimCommittedMeanwhile(): void
    {
        $this->queueFinished('gamma', '1');
        $firstFill = fn () => $this->fill(1, $this->source(7, priority: TaskPriority::Urgent), 1);

        $this->fill(2, $this->source(8, $firstFill, TaskPriority::Urgent), 1);

        self::assertSame([[7], 1, true], [$this->heldBySlots(), $this->buildStarts(), $this->marked()]);
        self::assertSame([['info', 'A build slot stays free while the review cap is full.', ['slot' => 2, 'review_cap' => 1, 'heads_in_flight' => 1]]], $this->log->cleanLogs());
    }

    // The older release's start row gets a lower id than the mark's start, as after the clock was set back, and must still end the mark.
    public function testAClaimByTheOlderReleaseEndsALiveMarkAlsoWhenItsStartIdIsLower(): void
    {
        $this->queueFinished('gamma', '1');
        $this->fill(1, $this->sourceOf(['alpha' => [7, TaskPriority::Urgent]]), 1);
        self::assertTrue($this->marked());

        $this->connection()->insert(
            'build_start',
            ['id' => Uuid::fromString('00000000-0000-7000-8000-000000000000'), 'project' => 'alpha', 'started_at' => '2026-12-02 09:00:00'],
            ['id' => UuidType::NAME],
        );

        self::assertFalse($this->marked());
    }

    // The maintainer scoped the rollback exception to the marked project, so a claim the older release makes for another project leaves the mark in place.
    public function testAClaimByTheOlderReleaseInAnotherProjectLeavesTheLiveMarkInPlace(): void
    {
        $this->queueFinished('gamma', '1');
        $this->fill(1, $this->sourceOf(['alpha' => [7, TaskPriority::Urgent]]), 1);

        $this->connection()->insert(
            'build_start',
            ['id' => Uuid::fromString('01900000-0000-7000-8000-000000000000'), 'project' => 'beta', 'started_at' => '2026-12-02 09:59:59'],
            ['id' => UuidType::NAME],
        );

        self::assertTrue($this->marked());
    }

    // The older release frees the marked slot and gives it to beta, whose count of start rows without a slot equals the one counted for alpha, so only the marked start's project tells the mark is stale.
    public function testTheOlderReleaseGivingTheMarkedSlotToAnotherProjectEndsTheMarkAlsoWhenTheCountsMatch(): void
    {
        $this->queueFinished('gamma', '1');
        $this->fill(1, $this->sourceOf(['alpha' => [7, TaskPriority::Urgent]]), 1);
        new LaneTasks($this->manager())->record('beta', 8);

        $this->connection()->executeStatement('UPDATE build_slot SET task = NULL, project = NULL, branch = NULL WHERE number = 1');
        $this->connection()->executeStatement("UPDATE build_slot SET task = (SELECT id FROM lane_task WHERE project = 'beta'), project = 'beta', branch = 'beta-8' WHERE number = 1");

        self::assertFalse($this->marked());
    }

    public function testAnUrgentTaskBehindANormalReworkStartsPastAFullReviewCapWhileTheListingIsIncomplete(): void
    {
        $this->queueFinished('gamma', '1');

        $this->fill(1, $this->scripted([new Task(7, 'Task 7', 70, 'fix/seven'), new Task(8, 'Task 8', null, null, TaskPriority::Urgent)]), 1);

        self::assertSame([[8], 1, true, 'unseen'], [$this->heldBySlots(), $this->buildStarts(), $this->marked(), $this->placeOf(7)]);
    }

    public function testAnUrgentTaskBehindNormalWorkInACompleteListingStartsPastAFullReviewCapWithOneMorePick(): void
    {
        $this->queueFinished('gamma', '1');

        $this->fill(1, $this->scripted([new Task(7, 'Task 7', 70, 'fix/seven'), new Task(6, 'Task 6', null, null), new Task(8, 'Task 8', null, null, TaskPriority::Urgent)], listed: true), 1);

        self::assertSame([[8], 1, 2, 'unseen', 'unseen'], [$this->heldBySlots(), $this->buildStarts(), $this->picks, $this->placeOf(7), $this->placeOf(6)]);
    }

    public function testOnlyNormalWorkPastAFullReviewCapLeavesTheSlotFreeAndRecordsNoWaitingRow(): void
    {
        $this->queueFinished('gamma', '1');

        $this->fill(1, $this->scripted([new Task(7, 'Task 7', 70, 'fix/seven'), new Task(6, 'Task 6', null, null)]), 1);

        self::assertSame([[], 0, 'unseen', 'unseen'], [$this->heldBySlots(), $this->buildStarts(), $this->placeOf(7), $this->placeOf(6)]);
        self::assertSame([['info', 'A build slot stays free while the review cap is full.', ['slot' => 1, 'review_cap' => 1, 'heads_in_flight' => 1]]], $this->log->cleanLogs());
    }

    public function testANormalTaskOfferedAgainEndsTheSearchForUrgentWorkPastAFullReviewCap(): void
    {
        $this->queueFinished('gamma', '1');

        $this->fill(1, $this->repeating(new Task(7, 'Task 7', 70, 'fix/seven')), 1);

        self::assertSame([[], 0, 'unseen'], [$this->heldBySlots(), $this->buildStarts(), $this->placeOf(7)]);
    }

    // The urgent rework's branch is held by slot 2 before the fill, so its claim is lost in that order every time.
    public function testAnUrgentNewTaskStartsPastAFullReviewCapAfterAnUrgentReworkIsLostAndANormalReworkFollows(): void
    {
        $this->queueFinished('gamma', '1');
        $this->holdTheBranchInSlot(2, 'fix/nine');
        $urgentRework = new Task(9, 'Task 9', 90, 'fix/nine', TaskPriority::Urgent);

        $this->fill(1, $this->scripted([$urgentRework, new Task(7, 'Task 7', 70, 'fix/seven'), new Task(8, 'Task 8', null, null, TaskPriority::Urgent)]), 1);

        self::assertSame([[8, 99], 1, true, 'unseen'], [$this->heldBySlots(), $this->buildStarts(), $this->marked(), $this->placeOf(7)]);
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

    private function source(int $number, ?Closure $duringThePick = null, TaskPriority $priority = TaskPriority::Normal): WorkSource
    {
        $source = self::createStub(WorkSource::class);
        $source->method('queue')->willReturn(WorkQueue::listed([new Task($number, 'Task '.$number, null, null, $priority)], []));
        $source->method('nextWork')->willReturnCallback(static function (string $project, WorkerState $worker, PassedOverTasks $passedOver) use ($number, $priority, &$duringThePick): WorkPick {
            if ($duringThePick instanceof Closure) {
                $hook = $duringThePick;
                $duringThePick = null;
                $hook();
            }

            return $passedOver->contains($number) ? WorkPick::nothing(NothingPicked::NoTaskReady) : WorkPick::picked(new Task($number, 'Task '.$number, null, null, $priority));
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
            $this->shares,
            new MockClock(self::WEDNESDAY),
            new ReviewCapAdmission($this->heads(), $cap, $this->log),
            HeadsInFlightChecks::off($source, $this->shares),
            new ClaimedBuildQueue(new QueuedBuilds($this->connection())),
            new RolledBackClaim(self::getContainer()->get(ManagerRegistry::class)),
            NoHolds::forBuilds(),
        )(new FillBuildSlot('alpha', $slot));
    }

    /**
     * @return list<mixed>
     */
    private function heldBySlots(): array
    {
        return $this->connection()->fetchFirstColumn('SELECT l.task FROM build_slot b JOIN lane_task l ON l.id = b.task ORDER BY b.number');
    }

    private function claimAgainAsTheOlderRelease(int $slot): void
    {
        $held = $this->connection()->fetchAssociative('SELECT task, project, branch FROM build_slot WHERE number = ?', [$slot]);
        self::assertIsArray($held);
        $this->connection()->executeStatement('UPDATE build_slot SET task = NULL, project = NULL, branch = NULL WHERE number = ?', [$slot]);
        $this->connection()->executeStatement('UPDATE build_slot SET task = ?, project = ?, branch = ? WHERE number = ?', [$held['task'], $held['project'], $held['branch'], $slot]);
        new BuildStarts($this->manager())->record('alpha', new MockClock(self::WEDNESDAY)->now());
    }

    private function buildStarts(): int
    {
        $rows = $this->connection()->fetchOne('SELECT COUNT(*) FROM build_start');
        self::assertIsNumeric($rows);

        return (int) $rows;
    }

    private function marked(): bool
    {
        return new BuildSlots($this->connection())->holdsABuildPastTheReviewCap();
    }

    private function queue(string $project, string $change): void
    {
        $this->heads()->queue(new PushedHead($project, new ChangeId($change), new CommitId(str_repeat($change, 40))), new MockClock(self::WEDNESDAY)->now());
    }

    /**
     * @param array<string, array{int, TaskPriority}> $picks
     */
    private function sourceOf(array $picks): WorkSource
    {
        $source = self::createStub(WorkSource::class);
        $source->method('queue')->willReturnCallback(static fn (string $project): WorkQueue => WorkQueue::listed(isset($picks[$project]) ? [new Task($picks[$project][0], 'Task '.$picks[$project][0], null, null, $picks[$project][1])] : [], []));
        $source->method('nextWork')->willReturnCallback(static function (string $project, WorkerState $worker, PassedOverTasks $passedOver) use ($picks): WorkPick {
            [$number, $priority] = $picks[$project] ?? [0, TaskPriority::Normal];

            return 0 === $number || $passedOver->contains($number) ? WorkPick::nothing(NothingPicked::NoTaskReady) : WorkPick::picked(new Task($number, 'Task '.$number, null, null, $priority));
        });

        return $source;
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

    private function placeOf(int $number): string
    {
        $this->manager()->clear();

        return $this->manager()->getRepository(LaneTask::class)->findOneBy(['task' => $number])?->place() ?? 'unseen';
    }

    private function connection(): Connection
    {
        return $this->manager()->getConnection();
    }

    private function manager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    // By default the listing is incomplete, as when a held task's pull request could not be read, so only the picks can tell where urgent work waits.
    /**
     * @param list<Task> $tasks
     */
    private function scripted(array $tasks, bool $listed = false): WorkSource
    {
        $source = self::createStub(WorkSource::class);
        $source->method('queue')->willReturn($listed ? WorkQueue::listed($tasks, []) : WorkQueue::incomplete());
        $source->method('nextWork')->willReturnCallback(function (string $project, WorkerState $worker, PassedOverTasks $passedOver) use ($tasks): WorkPick {
            ++$this->picks;
            $task = 'alpha' === $project ? array_find($tasks, static fn (Task $task): bool => !$passedOver->contains($task->number)) : null;

            return $task instanceof Task ? WorkPick::picked($task) : WorkPick::nothing(NothingPicked::NoTaskReady);
        });

        return $source;
    }

    private function repeating(Task $task): WorkSource
    {
        $source = self::createStub(WorkSource::class);
        $source->method('queue')->willReturn(WorkQueue::incomplete());
        $source->method('nextWork')->willReturn(WorkPick::picked($task));

        return $source;
    }

    private function holdTheBranchInSlot(int $slot, string $head): void
    {
        $slots = new BuildSlots($this->connection());
        $slots->open($slot);
        new LaneTasks($this->manager())->record('alpha', 99);
        self::assertTrue($slots->claim(Branch::of('alpha', 99, $head), new SlotClaim('alpha', 99, $slot, new DateTimeImmutable('2026-12-09T10:00:00Z'))));
    }
}
