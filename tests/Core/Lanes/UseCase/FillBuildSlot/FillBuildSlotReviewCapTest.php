<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Budget\Contract\ExpiringRoom;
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
use Intakt\Core\Lanes\Infrastructure\LedgerOpenPullRequestCounts;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\Claim;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlot;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlotHandler;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\HeadsInFlightCheck;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\ReviewCapAdmission;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\Walk;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\WorkSource\Contract\NothingPicked;
use Intakt\Plugin\WorkSource\Contract\PassedOverTasks;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\TaskPriority;
use Intakt\Plugin\WorkSource\Contract\WorkerState;
use Intakt\Plugin\WorkSource\Contract\WorkPick;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;

#[Group('persistence')]
#[CoversClass(ReviewCapAdmission::class)]
#[CoversClass(FillBuildSlotHandler::class)]
#[CoversClass(Claim::class)]
#[CoversClass(ReviewLaneHeads::class)]
#[UsesClass(ReviewCap::class)]
#[UsesClass(HeadWait::class)]
#[UsesClass(ReviewLaneHead::class)]
#[UsesClass(PushedHead::class)]
#[UsesClass(HeadsInFlightCheck::class)]
#[UsesClass(LedgerOpenPullRequestCounts::class)]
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

    public function testAFillIsRefusedAndAsksNoWorkSourceWhileHeadsWithFinishedCiOfAnyProjectFillTheReviewCap(): void
    {
        $this->queueFinished('beta', '1');
        $this->queueFinished('gamma', '2');
        $source = $this->createMock(WorkSource::class);
        $source->expects(self::never())->method('nextWork');

        $this->fill(1, $source, 2);

        self::assertSame([[], 0], [$this->heldBySlots(), $this->buildStarts()]);
        self::assertSame([['info', 'A build slot stays free while the review cap is full.', ['slot' => 1, 'review_cap' => 2, 'heads_in_flight' => 2]]], $this->log->cleanLogs());
    }

    public function testExpiringRoomNeverLiftsAFullReviewCapOfAProjectAtItsInFlightLimit(): void
    {
        $this->queueFinished('alpha', '1');
        $source = $this->createMock(WorkSource::class);
        $source->expects(self::never())->method('nextWork');
        $room = $this->createMock(ExpiringRoom::class);
        $room->expects(self::never())->method('inTypicalBuilds');
        $atTheLimit = new HeadsInFlightCheck($source, new LedgerOpenPullRequestCounts(new InMemoryLedger(), $this->log, ['alpha' => 1], 2, new BuildSlots(self::getContainer()->get(EntityManagerInterface::class)->getConnection())), $room, $this->log);

        $this->handler($source, 1, $atTheLimit)(new FillBuildSlot('alpha', 1));

        self::assertSame([[], 0], [$this->heldBySlots(), $this->buildStarts()]);
        self::assertCount(1, $this->log->cleanLogs());
    }

    public function testHeadsWaitingForCiDoNotHoldAFillAtTheReviewCap(): void
    {
        $this->queueFinished('alpha', '1');
        $this->queue('alpha', '2');
        $this->queue('beta', '3');

        $this->fill(1, $this->source(7), 2);

        self::assertSame([[7], 1, []], [$this->heldBySlots(), $this->buildStarts(), $this->log->cleanLogs()]);
    }

    public function testAnUrgentPickIsRefusedTooWhileTheReviewCapIsFull(): void
    {
        $this->queueFinished('alpha', '1');

        $this->fill(1, $this->source(7, priority: TaskPriority::Urgent), 1);

        self::assertSame([[], 0], [$this->heldBySlots(), $this->buildStarts()]);
        self::assertCount(1, $this->log->cleanLogs());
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

    private function fill(int $slot, WorkSource $source, int $cap): void
    {
        $this->handler($source, $cap, HeadsInFlightChecks::off($source, ['alpha' => 100]))(new FillBuildSlot('alpha', $slot));
    }

    private function handler(WorkSource $source, int $cap, HeadsInFlightCheck $headsInFlight): FillBuildSlotHandler
    {
        return new FillBuildSlotHandler(
            $source,
            new BuildSlots($this->connection()),
            new LaneTasks($this->manager()),
            new BuildStarts($this->manager()),
            $this->manager(),
            self::getContainer()->get('state_machine.lane_task'),
            2,
            ['alpha' => 100],
            new MockClock(self::WEDNESDAY),
            new ReviewCapAdmission($this->heads(), $cap, $this->log),
            $headsInFlight,
        );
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

    private function queue(string $project, string $change): void
    {
        $this->heads()->queue(new PushedHead($project, new ChangeId($change), new CommitId(str_repeat($change, 40))), new MockClock(self::WEDNESDAY)->now());
    }

    private function source(int $number, ?Closure $duringThePick = null, TaskPriority $priority = TaskPriority::Normal): WorkSource
    {
        $source = self::createStub(WorkSource::class);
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
}
