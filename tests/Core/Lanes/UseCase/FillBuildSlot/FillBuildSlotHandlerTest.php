<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Domain\BuildSlot;
use Intakt\Core\Lanes\Domain\LaneTask;
use Intakt\Core\Lanes\Domain\LaneTaskState;
use Intakt\Core\Lanes\Domain\LaneTaskTransition;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\LaneTaskMarkingStore;
use Intakt\Core\Lanes\Infrastructure\LaneTasks;
use Intakt\Core\Lanes\Infrastructure\LaneTaskStateMachine;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlot;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlotHandler;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\WorkQueue;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

#[Group('persistence')]
#[CoversClass(FillBuildSlotHandler::class)]
#[CoversClass(BuildSlots::class)]
#[CoversClass(LaneTasks::class)]
#[CoversClass(BuildSlot::class)]
#[UsesClass(FillBuildSlot::class)]
#[UsesClass(LaneTask::class)]
#[UsesClass(LaneTaskState::class)]
#[UsesClass(LaneTaskTransition::class)]
#[UsesClass(LaneTaskStateMachine::class)]
#[UsesClass(LaneTaskMarkingStore::class)]
final class FillBuildSlotHandlerTest extends KernelTestCase
{
    public function testEachOfTwoSlotsTakesOneTaskInTheGivenOrder(): void
    {
        $order = [7, 3, 9];

        $this->fill(1, $order);
        $this->fill(2, $order);

        self::assertSame(['building', 'building', 'unseen'], $this->placesOf(...$order));
        self::assertSame([7, 3], $this->heldBySlots());
    }

    public function testAFreeSlotTakesTheFirstTaskOfTheOrderNotTheLowestIssueNumber(): void
    {
        $this->fill(1, [9, 3]);

        self::assertSame([9], $this->heldBySlots());
    }

    // Forced order: the stale reader still sees the task as waiting, so only the claim statement can refuse it.
    public function testTwoSlotsClaimingOneTaskLeaveItWithTheFirst(): void
    {
        $this->fill(1, [7]);
        $id = $this->taskNumbered(7)->id();
        $this->slots()->open(2);

        self::assertFalse($this->slots()->claim(2, $id));
        self::assertTrue($this->slots()->isFree(2));
    }

    public function testASlotMovesOnToTheNextTaskWhenTheFirstIsAlreadyBuilding(): void
    {
        $this->fill(1, [7]);

        $this->fill(2, [7, 8]);

        self::assertSame([7, 8], $this->heldBySlots());
    }

    public function testATaskStaysWaitingWhenEverySlotIsBusy(): void
    {
        $this->fill(1, [7]);
        $this->fill(2, [8]);

        $this->fill(1, [9]);
        $this->fill(2, [9]);

        self::assertSame(['unseen'], $this->placesOf(9));
        self::assertSame([7, 8], $this->heldBySlots());
    }

    public function testASlotBeyondTheConfiguredCountTakesNothing(): void
    {
        $this->fill(3, [7]);

        self::assertSame([], $this->heldBySlots());
    }

    public function testASlotTakesNothingWhenTheOrderIsEmpty(): void
    {
        $this->fill(1, []);

        self::assertSame([], $this->heldBySlots());
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($this->manager())->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());
    }

    /**
     * @param list<int> $order
     */
    private function fill(int $slot, array $order): void
    {
        $source = self::createStub(WorkSource::class);
        $source->method('queue')->willReturn(WorkQueue::listed(
            array_map(static fn (int $number): Task => new Task($number, 'Task '.$number, null), $order),
            [],
        ));

        $handler = new FillBuildSlotHandler(
            $source,
            $this->slots(),
            $this->tasks(),
            $this->manager(),
            self::getContainer()->get('state_machine.lane_task'),
            2,
        );
        $handler(new FillBuildSlot('demo', $slot));
    }

    /**
     * @return list<string>
     */
    private function placesOf(int ...$numbers): array
    {
        return array_values(array_map(fn (int $number): string => $this->findTask($number)?->place() ?? 'unseen', $numbers));
    }

    private function taskNumbered(int $number): LaneTask
    {
        return $this->findTask($number) ?? self::fail('No lane task.');
    }

    private function findTask(int $number): ?LaneTask
    {
        return $this->manager()->getRepository(LaneTask::class)->findOneBy(['task' => $number]);
    }

    /**
     * @return list<int>
     */
    private function heldBySlots(): array
    {
        $this->manager()->clear();
        $held = [];

        foreach ($this->manager()->getRepository(BuildSlot::class)->findBy([], ['number' => 'ASC']) as $slot) {
            $held[] = null === $slot->task() ? null : $this->manager()->find(LaneTask::class, $slot->task())?->task();
        }

        return array_values(array_filter($held, static fn (?int $number): bool => null !== $number));
    }

    private function slots(): BuildSlots
    {
        return new BuildSlots(self::getContainer()->get('doctrine.dbal.default_connection'));
    }

    private function tasks(): LaneTasks
    {
        return new LaneTasks($this->manager());
    }

    private function manager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
