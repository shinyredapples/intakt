<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\ReleaseBuildSlot;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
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
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

#[Group('persistence')]
#[CoversClass(ReleaseBuildSlotHandler::class)]
#[CoversClass(BuildSlots::class)]
#[CoversClass(LaneTask::class)]
#[UsesClass(PassedOverTasks::class)]
#[UsesClass(ReleaseBuildSlot::class)]
#[UsesClass(SlotClaim::class)]
#[UsesClass(FillBuildSlot::class)]
#[UsesClass(FillBuildSlotHandler::class)]
#[UsesClass(LaneTasks::class)]
#[UsesClass(BuildSlot::class)]
#[UsesClass(Branch::class)]
#[UsesClass(LaneTaskState::class)]
#[UsesClass(LaneTaskTransition::class)]
#[UsesClass(LaneTaskStateMachine::class)]
#[UsesClass(LaneTaskMarkingStore::class)]
#[UsesClass(ReviewCapAdmission::class)]
#[UsesClass(ReviewLaneHeads::class)]
#[UsesClass(ProjectsWithAShare::class)]
final class ReleaseBuildSlotHandlerTest extends KernelTestCase
{
    /** @var list<object> */
    private array $queued = [];

    /** @var list<bool> */
    private array $queuedInATransaction = [];

    /** @var array<int|string, int> */
    private array $shares = ['demo' => 100];

    /** @var list<Task> */
    private array $order = [];

    public function testATaskThatCannotStartIsParkedWithItsReason(): void
    {
        $this->theOrderIs(new Task(7, 'Task 7', null, null), new Task(8, 'Task 8', null, null));
        $this->fill(1);

        $this->release(1, 7, 'The project image does not build.');

        self::assertSame('parked', $this->placeOf(7));
        self::assertSame('The project image does not build.', $this->whyWaits(7));
    }

    public function testTheReleasedSlotTakesTheNextTaskOfTheOrder(): void
    {
        $this->theOrderIs(new Task(7, 'Task 7', null, null), new Task(8, 'Task 8', null, null));
        $this->fill(1);

        $this->release(1, 7, 'The project image does not build.');
        $this->fillWhatWasQueued();

        self::assertEquals([new FillBuildSlot('demo', 1)], $this->queued);
        self::assertEquals([1 => 8], $this->heldBySlots());
        self::assertSame('building', $this->placeOf(8));
    }

    public function testAReleasedSlotQueuesOneFillPerProjectWithAShareAboveZeroInsideTheReleaseTransaction(): void
    {
        $this->theOrderIs(new Task(7, 'Task 7', null, null));
        $this->fill(1);
        $this->shares = ['alpha' => 60, 'demo' => 40, 'paused' => 0];

        $this->release(1, 7, 'The project image does not build.');

        self::assertEquals([new FillBuildSlot('alpha', 1), new FillBuildSlot('demo', 1)], $this->queued);
        self::assertSame([true, true], $this->queuedInATransaction);
    }

    public function testAParkedTaskIsPassedOverByEveryLaterFill(): void
    {
        $this->theOrderIs(new Task(7, 'Task 7', null, null));
        $this->fill(1);
        $this->release(1, 7, 'The project image does not build.');

        $this->fill(1);
        $this->fill(2);

        self::assertSame([], $this->heldBySlots());
        self::assertSame('parked', $this->placeOf(7));
    }

    public function testReleasingOneSlotLeavesTheOtherSlotsTaskAndBranchAsTheyWere(): void
    {
        $this->theOrderIs(new Task(7, 'Task 7', null, null), new Task(8, 'Task 8', 42, 'feat/8-rework'));
        $this->fill(1);
        $this->fill(2);
        $slotTwo = $this->rowOfSlot(2);

        $this->release(1, 7, 'The project image does not build.');

        self::assertSame($slotTwo, $this->rowOfSlot(2));
        self::assertSame('building', $this->placeOf(8));
    }

    // A release delivered again after its fill ran: the slot holds task 8 by then, which must stay.
    public function testAReleaseDeliveredAgainLeavesTheTaskTheSlotTookSince(): void
    {
        $this->theOrderIs(new Task(7, 'Task 7', null, null), new Task(8, 'Task 8', null, null));
        $this->fill(1);
        $this->release(1, 7, 'The project image does not build.');
        $this->fillWhatWasQueued();

        $this->release(1, 7, 'The project image does not build.');

        self::assertEquals([1 => 8], $this->heldBySlots());
        self::assertSame('building', $this->placeOf(8));
    }

    public function testAReleaseOfAnotherSlotThanTheOneHoldingTheTaskChangesNoRow(): void
    {
        $this->theOrderIs(new Task(7, 'Task 7', null, null), new Task(8, 'Task 8', null, null));
        $this->fill(1);
        $this->fill(2);

        $this->release(2, 7, 'The project image does not build.');

        self::assertEquals([1 => 7, 2 => 8], $this->heldBySlots());
        self::assertSame(['building', 'building'], [$this->placeOf(7), $this->placeOf(8)]);
        self::assertNull($this->whyWaits(7));
    }

    // The state is moved past the state machine, because no transition leaves a held task anywhere but building; the release must then keep the slot rather than free a task it cannot park.
    public function testAHeldTaskThatIsNoLongerBuildingKeepsItsSlot(): void
    {
        $this->theOrderIs(new Task(7, 'Task 7', null, null));
        $this->fill(1);
        $this->connection()->executeStatement("UPDATE lane_task SET state = 'pushed' WHERE task = 7");

        $this->release(1, 7, 'The project image does not build.');

        self::assertEquals([1 => 7], $this->heldBySlots());
        self::assertSame('pushed', $this->placeOf(7));
        self::assertNull($this->whyWaits(7));
    }

    // The flush writes nothing, because an update that matches no row raises nothing on any engine, and only the read back tells the two apart.
    public function testATaskWhoseParkIsNotStoredKeepsItsSlot(): void
    {
        $this->theOrderIs(new Task(7, 'Task 7', null, null));
        $this->fill(1);
        $storingNothing = self::createStub(EntityManagerInterface::class);

        new ReleaseBuildSlotHandler($this->slots(), $this->tasks(), $storingNothing, self::getContainer()->get('state_machine.lane_task'), self::createStub(MessageBusInterface::class), $this->shares)(new ReleaseBuildSlot('demo', 1, 7, 'The project image does not build.'));
        $this->manager()->clear();

        self::assertEquals([1 => 7], $this->heldBySlots());
        self::assertSame('building', $this->placeOf(7));
    }

    #[TestWith([BuildEnd::Pushed, 'pushed'])]
    #[TestWith([BuildEnd::Failed, 'failed'])]
    public function testABuildThatEndedMovesItsTaskOnAndItsSlotTakesTheNextTask(BuildEnd $end, string $place): void
    {
        $this->theOrderIs(new Task(7, 'Task 7', null, null), new Task(8, 'Task 8', null, null));
        $this->fill(1);

        $this->handle(new ReleaseBuildSlot('demo', 1, 7, 'the build ended', $end));
        self::assertSame([], $this->heldBySlots());
        $this->fillWhatWasQueued();

        self::assertSame($place, $this->placeOf(7));
        self::assertNull($this->whyWaits(7));
        self::assertEquals([1 => 8], $this->heldBySlots());
    }

    #[TestWith([BuildEnd::Asked])]
    #[TestWith([BuildEnd::NotStarted])]
    public function testABuildThatAskedOrCouldNotStartParksItsTaskWithTheReason(BuildEnd $end): void
    {
        $this->theOrderIs(new Task(7, 'Task 7', null, null));
        $this->fill(1);

        $this->handle(new ReleaseBuildSlot('demo', 1, 7, 'the build asked a question', $end));

        self::assertSame([], $this->heldBySlots());
        self::assertSame('parked', $this->placeOf(7));
        self::assertSame('the build asked a question', $this->whyWaits(7));
    }

    // Forced order: the slot took task 8 between the two releases, so the second one must leave it there.
    public function testASecondReleaseOfAnEndedBuildLeavesTheTaskTheSlotTookSince(): void
    {
        $this->theOrderIs(new Task(7, 'Task 7', null, null), new Task(8, 'Task 8', null, null));
        $this->fill(1);
        $this->handle(new ReleaseBuildSlot('demo', 1, 7, 'the build pushed its change', BuildEnd::Pushed));
        $this->fillWhatWasQueued();

        $this->handle(new ReleaseBuildSlot('demo', 1, 7, 'the build failed', BuildEnd::Failed));

        self::assertEquals([1 => 8], $this->heldBySlots());
        self::assertSame(['pushed', 'building'], [$this->placeOf(7), $this->placeOf(8)]);
    }

    // Forced order: the slot claimed the same task again before the release of its earlier claim arrived, microseconds apart because the slot stores its claim to the microsecond.
    public function testAReleaseOfAnEarlierClaimLeavesTheSameTaskClaimedAgainInItsSlot(): void
    {
        $this->theOrderIs(new Task(7, 'Task 7', null, null));
        $this->fill(1);
        $earlier = new DateTimeImmutable('2026-12-07T10:00:00Z');
        $again = $earlier->modify('+250 microseconds');
        self::assertTrue($this->slots()->release(1, 'demo', 7));
        self::assertTrue($this->slots()->claim(Branch::of('demo', 7, null), new SlotClaim('demo', 7, 1, $again)));

        $this->handle(new ReleaseBuildSlot('demo', 1, 7, 'the build failed', BuildEnd::Failed, $earlier));
        self::assertEquals([1 => 7], $this->heldBySlots());
        self::assertSame('building', $this->placeOf(7));

        $this->handle(new ReleaseBuildSlot('demo', 1, 7, 'the build pushed its change', BuildEnd::Pushed, $again));
        self::assertSame([], $this->heldBySlots());
        self::assertSame('pushed', $this->placeOf(7));
    }

    public function testAnEndThatIsNotStoredKeepsTheTaskBuildingInItsSlot(): void
    {
        $this->theOrderIs(new Task(7, 'Task 7', null, null));
        $this->fill(1);

        new ReleaseBuildSlotHandler($this->slots(), $this->tasks(), self::createStub(EntityManagerInterface::class), self::getContainer()->get('state_machine.lane_task'), self::createStub(MessageBusInterface::class), $this->shares)(new ReleaseBuildSlot('demo', 1, 7, 'the build pushed its change', BuildEnd::Pushed));
        $this->manager()->clear();

        self::assertEquals([1 => 7], $this->heldBySlots());
        self::assertSame('building', $this->placeOf(7));
    }

    // The same message without the end and the claim time, because that is the body an upgrade finds queued by the release before.
    public function testAReleaseQueuedBeforeItNamedAnEndParksItsTask(): void
    {
        $this->theOrderIs(new Task(7, 'Task 7', null, null));
        $this->fill(1);
        $body = str_replace(['":6:{', 's:3:"end";N;', 's:9:"claimedAt";N;'], ['":4:{', '', ''], serialize(new ReleaseBuildSlot('demo', 1, 7, 'The project image does not build.')));
        self::assertDoesNotMatchRegularExpression('/"end"|"claimedAt"/', $body);
        $queuedBefore = unserialize($body, ['allowed_classes' => [ReleaseBuildSlot::class]]);
        self::assertInstanceOf(ReleaseBuildSlot::class, $queuedBefore);

        $this->handle($queuedBefore);

        self::assertSame([], $this->heldBySlots());
        self::assertSame('parked', $this->placeOf(7));
        self::assertSame('The project image does not build.', $this->whyWaits(7));
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($this->manager())->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());
    }

    private function theOrderIs(Task ...$tasks): void
    {
        $this->order = array_values($tasks);
    }

    private function fill(int $slot): void
    {
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(function (string $project, WorkerState $worker, PassedOverTasks $passedOver): WorkPick {
            $next = array_find($this->order, static fn (Task $task): bool => !$passedOver->contains($task->number));

            return $next instanceof Task ? WorkPick::picked($next) : WorkPick::nothing(NothingPicked::NoTaskReady);
        });

        new FillBuildSlotHandler($source, $this->slots(), $this->tasks(), new BuildStarts($this->manager()), $this->manager(), self::getContainer()->get('state_machine.lane_task'), 2, ['demo' => 100], new MockClock(), new ReviewCapAdmission(new ReviewLaneHeads($this->manager()), 2, new NullLogger()), HeadsInFlightChecks::off($source, ['demo' => 100]), new QueuedBuilds($this->manager()->getConnection()), new RolledBackClaim(self::getContainer()->get(ManagerRegistry::class)), NoHolds::forBuilds())(new FillBuildSlot('demo', $slot));
    }

    private function release(int $slot, int $task, string $reason): void
    {
        $this->handle(new ReleaseBuildSlot('demo', $slot, $task, $reason));
    }

    private function handle(ReleaseBuildSlot $release): void
    {
        $bus = self::createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            $this->queued[] = $message;
            $this->queuedInATransaction[] = $this->connection()->isTransactionActive();

            return new Envelope($message);
        });

        new ReleaseBuildSlotHandler($this->slots(), $this->tasks(), $this->manager(), self::getContainer()->get('state_machine.lane_task'), $bus, $this->shares)($release);
    }

    private function fillWhatWasQueued(): void
    {
        foreach ($this->queued as $message) {
            self::assertInstanceOf(FillBuildSlot::class, $message);
            $this->fill($message->slot);
        }
    }

    private function placeOf(int $number): string
    {
        $place = $this->connection()->fetchOne('SELECT state FROM lane_task WHERE task = ?', [$number]);
        self::assertIsString($place);

        return $place;
    }

    private function whyWaits(int $number): ?string
    {
        $this->manager()->clear();

        return $this->manager()->getRepository(LaneTask::class)->findOneBy(['task' => $number])?->whyItWaits();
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

    /**
     * @return array<string, mixed>
     */
    private function rowOfSlot(int $number): array
    {
        $row = $this->connection()->fetchAssociative('SELECT * FROM build_slot WHERE number = ?', [$number]);
        self::assertIsArray($row);

        return $row;
    }

    private function slots(): BuildSlots
    {
        return new BuildSlots($this->connection());
    }

    private function tasks(): LaneTasks
    {
        return new LaneTasks($this->manager());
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
