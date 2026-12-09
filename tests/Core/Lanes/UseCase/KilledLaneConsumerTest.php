<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Lanes\Domain\Branch;
use Intakt\Core\Lanes\Domain\BuildSlot;
use Intakt\Core\Lanes\Domain\LaneTask;
use Intakt\Core\Lanes\Domain\LaneTaskState;
use Intakt\Core\Lanes\Domain\LaneTaskTransition;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\BuildStarts;
use Intakt\Core\Lanes\Infrastructure\LaneTaskMarkingStore;
use Intakt\Core\Lanes\Infrastructure\LaneTasks;
use Intakt\Core\Lanes\Infrastructure\LaneTaskStateMachine;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\ClaimedBuildQueue;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlot;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlotHandler;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\ReviewCapAdmission;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\RolledBackClaim;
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
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection as DoctrineQueue;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Workflow\WorkflowInterface;

// Each consumer runs in a forked process on a connection of its own and is killed with SIGKILL at a forced point, because only a process that dies runs no further line and loses its open transaction as a killed queue worker does. Messenger then hands the unacknowledged message out again, which the test does by handling it once more.
#[Group('persistence')]
#[RequiresPhpExtension('pcntl')]
#[RequiresPhpExtension('posix')]
#[CoversClass(FillBuildSlotHandler::class)]
#[UsesClass(ClaimedBuildQueue::class)]
#[CoversClass(ReleaseBuildSlotHandler::class)]
#[CoversClass(BuildSlots::class)]
#[UsesClass(PassedOverTasks::class)]
#[UsesClass(FillBuildSlot::class)]
#[UsesClass(ReleaseBuildSlot::class)]
#[UsesClass(LaneTasks::class)]
#[UsesClass(BuildSlot::class)]
#[UsesClass(Branch::class)]
#[UsesClass(LaneTask::class)]
#[UsesClass(LaneTaskState::class)]
#[UsesClass(LaneTaskTransition::class)]
#[UsesClass(LaneTaskStateMachine::class)]
#[UsesClass(LaneTaskMarkingStore::class)]
#[UsesClass(ReviewCapAdmission::class)]
#[UsesClass(ReviewLaneHeads::class)]
final class KilledLaneConsumerTest extends KernelTestCase
{
    private const string REASON = 'The project image does not build.';

    /** @var list<object> */
    private array $queued = [];

    public function testAConsumerKilledInsideItsClaimLeavesTheSlotFreeAndTheTaskWaiting(): void
    {
        $this->killedWhile(fn (EntityManagerInterface $own) => $this->fillOn($own, 1, $this->killedAtTheStartCheck()));

        self::assertSame([], $this->heldBySlots());
        self::assertSame('waiting', $this->placeOf(7));
    }

    public function testAFillDeliveredAgainAfterAConsumerWasKilledInsideItsClaimTakesTheTask(): void
    {
        $this->killedWhile(fn (EntityManagerInterface $own) => $this->fillOn($own, 1, $this->killedAtTheStartCheck()));

        $this->fillOn($this->manager(), 1, $this->workflow());

        self::assertSame([1 => 7], $this->heldBySlots());
        self::assertSame('building', $this->placeOf(7));
    }

    public function testAFillDeliveredAgainAfterAConsumerWasKilledPastItsCommitKeepsTheTaskWithoutAskingForAPick(): void
    {
        $this->killedWhile(function (EntityManagerInterface $own): void {
            $this->fillOn($own, 1, $this->workflow());
            posix_kill(posix_getpid(), SIGKILL);
        });
        $source = $this->createMock(WorkSource::class);
        $source->expects($this->never())->method('nextWork');

        $this->handlerFor($this->manager(), $source, $this->workflow())(new FillBuildSlot('demo', 1));

        self::assertSame([1 => 7], $this->heldBySlots());
        self::assertSame('building', $this->placeOf(7));
    }

    public function testAConsumerKilledInOneSlotLeavesTheOtherSlotsTaskAndBranchAsTheyWere(): void
    {
        $this->fillOn($this->manager(), 2, $this->workflow());
        $slotTwo = $this->rowOfSlot(2);

        $this->killedWhile(fn (EntityManagerInterface $own) => $this->fillOn($own, 1, $this->killedAtTheStartCheck()));
        $this->fillOn($this->manager(), 1, $this->workflow());

        self::assertSame($slotTwo, $this->rowOfSlot(2));
        self::assertSame([1 => 7, 2 => 8], $this->heldBySlots());
    }

    public function testAReleaseDeliveredAgainAfterAConsumerWasKilledInsideItParksTheTaskAndFreesTheSlot(): void
    {
        $this->fillOn($this->manager(), 1, $this->workflow());
        $this->killedWhile(fn (EntityManagerInterface $own) => $this->releaseOn($own, $this->killedAtTheStartCheck(), $this->recordingBus()));
        self::assertSame([1 => 7], $this->heldBySlots());
        self::assertSame('building', $this->placeOf(7));

        $this->releaseOn($this->manager(), $this->workflow(), $this->recordingBus());

        self::assertSame([], $this->heldBySlots());
        self::assertSame('parked', $this->placeOf(7));
        self::assertEquals([new FillBuildSlot('demo', 1)], $this->queued);
    }

    public function testAConsumerKilledWhileQueuingTheFillLeavesTheTaskBuildingInItsSlot(): void
    {
        $this->fillOn($this->manager(), 1, $this->workflow());

        $this->killedWhile(fn (EntityManagerInterface $own) => $this->releaseOn($own, $this->workflow(), $this->killedAtDispatch()));

        self::assertSame([1 => 7], $this->heldBySlots());
        self::assertSame('building', $this->placeOf(7));
    }

    public function testAReleaseDeliveredAgainAfterAConsumerWasKilledWhileQueuingTheFillQueuesIt(): void
    {
        $this->fillOn($this->manager(), 1, $this->workflow());
        $this->killedWhile(fn (EntityManagerInterface $own) => $this->releaseOn($own, $this->workflow(), $this->killedAtDispatch()));

        $this->releaseOn($this->manager(), $this->workflow(), $this->recordingBus());

        self::assertSame([], $this->heldBySlots());
        self::assertEquals([new FillBuildSlot('demo', 1)], $this->queued);
        self::assertSame(self::REASON, $this->connection()->fetchOne('SELECT waits_because FROM lane_task WHERE task = 7'));
    }

    // The fill goes to a Doctrine transport on the consumer's own connection, because `doctrine://default` sends on the ORM's, so only a real send shows the fill rolled back with the release.
    public function testAConsumerKilledAfterSendingTheFillToTheDoctrineQueueLeavesNoFillAndTheTaskInItsSlot(): void
    {
        $this->fillOn($this->manager(), 1, $this->workflow());

        $this->killedWhile(fn (EntityManagerInterface $own) => $this->releaseOn($own, $this->workflow(), $this->sendingToTheQueueOf($own->getConnection(), $this->killThisConsumer(...))));

        self::assertSame([1 => 7], $this->heldBySlots());
        self::assertSame(0, $this->queue($this->connection())->getMessageCount());
    }

    public function testAReleaseOnTheDoctrineQueueCommitsTheFreeSlotWithItsFill(): void
    {
        $this->fillOn($this->manager(), 1, $this->workflow());

        $this->releaseOn($this->manager(), $this->workflow(), $this->sendingToTheQueueOf($this->connection(), static function (): void {}));

        self::assertSame([], $this->heldBySlots());
        self::assertEquals([new FillBuildSlot('demo', 1)], array_map(static fn (Envelope $queued): object => $queued->getMessage(), iterator_to_array($this->queue($this->connection())->get())));
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($this->manager())->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());
        $this->queue($this->connection())->setup();
    }

    // Both handlers ask can() inside their transaction, after the slot's row is written and before the task moves, so the kill lands between the two writes.
    private function killedAtTheStartCheck(): WorkflowInterface
    {
        $killed = self::createStub(WorkflowInterface::class);
        $killed->method('can')->willReturnCallback(static function (): bool {
            posix_kill(posix_getpid(), SIGKILL);

            return false;
        });

        return $killed;
    }

    private function fillOn(EntityManagerInterface $manager, int $slot, WorkflowInterface $workflow): void
    {
        $order = [new Task(7, 'Task 7', null, null), new Task(8, 'Task 8', 42, 'feat/8-rework'), new Task(9, 'Task 9', null, null)];
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(static function (string $project, WorkerState $worker, PassedOverTasks $passedOver) use ($order, $slot): WorkPick {
            // Slot 2 asks for the rework first, so the slot the test leaves alone holds a branch of a pull request.
            $wanted = 2 === $slot ? [$order[1], $order[0], $order[2]] : $order;
            $next = array_find($wanted, static fn (Task $task): bool => !$passedOver->contains($task->number));

            return $next instanceof Task ? WorkPick::picked($next) : WorkPick::nothing(NothingPicked::NoTaskReady);
        });

        $this->handlerFor($manager, $source, $workflow)(new FillBuildSlot('demo', $slot));
    }

    // Ended by another signal when the forced point is never reached, because such a consumer must neither pass as killed there nor run the rest of the tests.
    /**
     * @param Closure(EntityManagerInterface): void $consume
     */
    private function killedWhile(Closure $consume): void
    {
        $consumer = pcntl_fork();
        self::assertNotSame(-1, $consumer);

        if (0 === $consumer) {
            try {
                $shared = $this->manager();
                $consume(new EntityManager(DriverManager::getConnection($this->connection()->getParams()), $shared->getConfiguration()));
            } finally {
                posix_kill(posix_getpid(), SIGTERM);
            }
        }

        $status = 0;
        pcntl_waitpid($consumer, $status);
        self::assertIsInt($status);
        self::assertTrue(pcntl_wifsignaled($status));
        self::assertSame(SIGKILL, pcntl_wtermsig($status));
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

    private function placeOf(int $number): string
    {
        $place = $this->connection()->fetchOne('SELECT state FROM lane_task WHERE task = ?', [$number]);
        self::assertIsString($place);

        return $place;
    }

    private function manager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function workflow(): WorkflowInterface
    {
        $workflow = self::getContainer()->get('state_machine.lane_task');
        self::assertInstanceOf(WorkflowInterface::class, $workflow);

        return $workflow;
    }

    private function handlerFor(EntityManagerInterface $manager, WorkSource $source, WorkflowInterface $workflow): FillBuildSlotHandler
    {
        return new FillBuildSlotHandler($source, new BuildSlots($manager->getConnection()), new LaneTasks($manager), new BuildStarts($manager), $manager, $workflow, 2, ['demo' => 100], new MockClock(), new ReviewCapAdmission(new ReviewLaneHeads($manager), 2, new NullLogger()), HeadsInFlightChecks::off($source, ['demo' => 100]), new ClaimedBuildQueue(new QueuedBuilds($manager->getConnection())), new RolledBackClaim(self::getContainer()->get(ManagerRegistry::class)), NoHolds::forBuilds());
    }

    /**
     * @return array<string, mixed>
     */
    private function rowOfSlot(int $number): array
    {
        $row = $this->connection()->fetchAssociative('SELECT * FROM build_slot WHERE number = ?', [$number]);
        self::assertIsArray($row);

        return $row;
    }

    private function recordingBus(): MessageBusInterface
    {
        $bus = self::createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            $this->queued[] = $message;

            return new Envelope($message);
        });

        return $bus;
    }

    private function releaseOn(EntityManagerInterface $manager, WorkflowInterface $workflow, MessageBusInterface $bus): void
    {
        new ReleaseBuildSlotHandler(new BuildSlots($manager->getConnection()), new LaneTasks($manager), $manager, $workflow, $bus, ['demo' => 100])(new ReleaseBuildSlot('demo', 1, 7, self::REASON));
    }

    private function killedAtDispatch(): MessageBusInterface
    {
        $killed = self::createStub(MessageBusInterface::class);
        $killed->method('dispatch')->willReturnCallback(static function (object $message): Envelope {
            posix_kill(posix_getpid(), SIGKILL);

            return new Envelope($message);
        });

        return $killed;
    }

    private function killThisConsumer(): void
    {
        posix_kill(posix_getpid(), SIGKILL);
    }

    /**
     * @param Closure(): void $afterSending
     */
    private function sendingToTheQueueOf(Connection $connection, Closure $afterSending): MessageBusInterface
    {
        $queue = $this->queue($connection);
        $bus = self::createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (object $message) use ($queue, $afterSending): Envelope {
            $sent = $queue->send(new Envelope($message));
            $afterSending();

            return $sent;
        });

        return $bus;
    }

    private function queue(Connection $connection): DoctrineTransport
    {
        return new DoctrineTransport(new DoctrineQueue([], $connection), new PhpSerializer());
    }

    private function connection(): Connection
    {
        return $this->manager()->getConnection();
    }
}
