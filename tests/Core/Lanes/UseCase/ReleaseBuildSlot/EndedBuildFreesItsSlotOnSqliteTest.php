<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\ReleaseBuildSlot;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Core\Build\Domain\FinishedBuildClaim;
use Intakt\Core\Build\UseCase\BuildTask\BuildClaimedTaskHandler;
use Intakt\Core\Build\UseCase\BuildTask\ClaimedTaskNotBuilt;
use Intakt\Core\Build\UseCase\BuildTask\FinishedClaims;
use Intakt\Core\Build\UseCase\BuildTask\ReleaseSlotOfFailedBuild;
use Intakt\Core\Lanes\Contract\BuildEnd;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Intakt\Core\Lanes\Domain\Branch;
use Intakt\Core\Lanes\Domain\BuildSlot;
use Intakt\Core\Lanes\Domain\LaneTask;
use Intakt\Core\Lanes\Domain\LaneTaskState;
use Intakt\Core\Lanes\Domain\LaneTaskTransition;
use Intakt\Core\Lanes\Domain\ProjectsWithAShare;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\BuildStarts;
use Intakt\Core\Lanes\Infrastructure\LaneTaskMarkingStore;
use Intakt\Core\Lanes\Infrastructure\LaneTasks;
use Intakt\Core\Lanes\Infrastructure\LaneTaskStateMachine;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlot;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlotHandler;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\ReviewCapAdmission;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\RolledBackClaim;
use Intakt\Core\Lanes\UseCase\ReleaseBuildSlot\QueuedSlotRelease;
use Intakt\Core\Lanes\UseCase\ReleaseBuildSlot\ReleaseBuildSlot;
use Intakt\Core\Lanes\UseCase\ReleaseBuildSlot\ReleaseBuildSlotHandler;
use Intakt\Plugin\WorkSource\Contract\NothingPicked;
use Intakt\Plugin\WorkSource\Contract\PassedOverTasks;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\WorkerState;
use Intakt\Plugin\WorkSource\Contract\WorkPick;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot\HeadsInFlightChecks;
use Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot\NoHolds;
use Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot\QueuedBuilds;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Throwable;

// From the claim of a real fill to the next one, because the build names the claim by the moment its message carries, and only a release that matches the moment the slot stored frees it.
#[Group('persistence')]
#[CoversClass(QueuedSlotRelease::class)]
#[CoversClass(ReleaseBuildSlotHandler::class)]
#[CoversClass(ReleaseSlotOfFailedBuild::class)]
#[UsesClass(BuildClaimedTask::class)]
#[UsesClass(BuildClaimedTaskHandler::class)]
#[UsesClass(ClaimedTaskNotBuilt::class)]
#[UsesClass(FinishedBuildClaim::class)]
#[UsesClass(FinishedClaims::class)]
#[UsesClass(PassedOverTasks::class)]
#[UsesClass(ReleaseBuildSlot::class)]
#[UsesClass(SlotClaim::class)]
#[UsesClass(FillBuildSlot::class)]
#[UsesClass(FillBuildSlotHandler::class)]
#[UsesClass(BuildSlots::class)]
#[UsesClass(LaneTasks::class)]
#[UsesClass(LaneTask::class)]
#[UsesClass(BuildSlot::class)]
#[UsesClass(Branch::class)]
#[UsesClass(LaneTaskState::class)]
#[UsesClass(LaneTaskTransition::class)]
#[UsesClass(LaneTaskStateMachine::class)]
#[UsesClass(LaneTaskMarkingStore::class)]
#[UsesClass(ReviewCapAdmission::class)]
#[UsesClass(ReviewLaneHeads::class)]
#[UsesClass(ProjectsWithAShare::class)]
final class EndedBuildFreesItsSlotOnSqliteTest extends KernelTestCase
{
    private QueuedBuilds $queue;

    private MockClock $clock;

    #[TestWith([BuildEnd::Pushed, 'pushed'])]
    #[TestWith([BuildEnd::Failed, 'failed'])]
    #[TestWith([BuildEnd::Asked, 'parked'])]
    #[TestWith([BuildEnd::NotStarted, 'parked'])]
    public function testABuildThatEndedMovesItsTaskOnAndItsSlotTakesTheNextTask(BuildEnd $end, string $place): void
    {
        $build = $this->buildOfTheFirstTask();

        new QueuedSlotRelease($this->queue)->release(new SlotClaim($build->project, $build->issue, $build->slot, $build->claimedAt), $end);
        $this->workTheQueue();

        self::assertSame([7 => $place, 8 => 'building'], $this->places());
        self::assertSame([1 => 8], $this->heldBySlots());
    }

    public function testABuildMessageThatFailedForGoodParksItsTaskAndItsSlotTakesTheNextTask(): void
    {
        $build = $this->buildOfTheFirstTask();

        $this->failForGood($build, new RuntimeException('The ledger is locked.'));
        $this->workTheQueue();

        self::assertSame([7 => 'parked', 8 => 'building'], $this->places());
        self::assertSame([1 => 8], $this->heldBySlots());
    }

    public function testABuildThatCrashedWithItsReleaseNotQueuedFailsItsTaskAndItsSlotTakesTheNextTask(): void
    {
        $build = $this->buildOfTheFirstTask();
        $crash = ClaimedTaskNotBuilt::stopped($build, new RuntimeException('The disk is full.'))->withItsSlotKept(BuildEnd::Failed, new RuntimeException('The queue is locked.'));

        $this->failForGood($build, $crash);
        $this->workTheQueue();

        self::assertSame([7 => 'failed', 8 => 'building'], $this->places());
        self::assertSame([1 => 8], $this->heldBySlots());
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($this->manager())->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());
        $this->queue = new QueuedBuilds($this->connection());
        // With microseconds, because the slot stores its claim to the microsecond and a rounded moment would free nothing.
        $this->clock = new MockClock('2026-12-07T10:00:00.123456Z');
    }

    private function buildOfTheFirstTask(): BuildClaimedTask
    {
        $this->fill(new FillBuildSlot('demo', 1));

        self::assertSame([1 => 7], $this->heldBySlots());
        self::assertCount(1, $this->queue->messages);

        return $this->queue->messages[0];
    }

    private function fill(FillBuildSlot $fill): void
    {
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(static function (string $project, WorkerState $worker, PassedOverTasks $passedOver): WorkPick {
            $next = array_find([new Task(7, 'Task 7', null, null), new Task(8, 'Task 8', null, null)], static fn (Task $task): bool => !$passedOver->contains($task->number));

            return $next instanceof Task ? WorkPick::picked($next) : WorkPick::nothing(NothingPicked::NoTaskReady);
        });

        new FillBuildSlotHandler($source, $this->slots(), $this->tasks(), new BuildStarts($this->manager()), $this->manager(), self::getContainer()->get('state_machine.lane_task'), 1, ['demo' => 100], $this->clock, new ReviewCapAdmission(new ReviewLaneHeads($this->manager()), 2, new NullLogger()), HeadsInFlightChecks::off($source, ['demo' => 100]), $this->queue, new RolledBackClaim(self::getContainer()->get(ManagerRegistry::class)), NoHolds::forBuilds())($fill);
    }

    private function failForGood(BuildClaimedTask $build, Throwable $failure): void
    {
        $listener = new ReleaseSlotOfFailedBuild(new QueuedSlotRelease($this->queue), new FinishedClaims($this->connection(), $this->clock), new LockFactory(new InMemoryStore()), new NullLogger());

        $listener(new WorkerMessageFailedEvent(new Envelope($build), 'async', $failure));
    }

    // Handled after the send returned, as a worker does, because the listener queues inside its own transaction.
    private function workTheQueue(): void
    {
        while (null !== $message = array_shift($this->queue->releases)) {
            match (true) {
                $message instanceof ReleaseBuildSlot => $this->release($message),
                $message instanceof FillBuildSlot => $this->fill($message),
            };
        }
    }

    private function release(ReleaseBuildSlot $release): void
    {
        new ReleaseBuildSlotHandler($this->slots(), $this->tasks(), $this->manager(), self::getContainer()->get('state_machine.lane_task'), $this->queue, ['demo' => 100])($release);
    }

    /**
     * @return array<int, string>
     */
    private function places(): array
    {
        $places = [];
        foreach ($this->connection()->fetchAllKeyValue('SELECT task, state FROM lane_task ORDER BY task') as $task => $place) {
            self::assertIsString($place);
            $places[(int) $task] = $place;
        }

        return $places;
    }

    /**
     * @return array<int, int>
     */
    private function heldBySlots(): array
    {
        $held = [];
        foreach ($this->connection()->fetchAllKeyValue('SELECT b.number, l.task FROM build_slot b JOIN lane_task l ON l.id = b.task ORDER BY b.number') as $slot => $task) {
            self::assertIsNumeric($task);
            $held[(int) $slot] = (int) $task;
        }

        return $held;
    }

    private function slots(): BuildSlots
    {
        return new BuildSlots($this->connection());
    }

    private function tasks(): LaneTasks
    {
        return new LaneTasks($this->manager());
    }

    private function manager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function connection(): Connection
    {
        return $this->manager()->getConnection();
    }
}
