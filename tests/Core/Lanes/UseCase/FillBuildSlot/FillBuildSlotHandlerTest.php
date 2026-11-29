<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Domain\Branch;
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
use Intakt\Plugin\WorkSource\Contract\NothingPicked;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\WorkerState;
use Intakt\Plugin\WorkSource\Contract\WorkPick;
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
#[CoversClass(Branch::class)]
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
        self::assertEquals([7, 3], $this->heldBySlots());
    }

    public function testAFreeSlotTakesTheFirstTaskOfTheOrderNotTheLowestIssueNumber(): void
    {
        $this->fill(1, [9, 3]);

        self::assertEquals([9], $this->heldBySlots());
    }

    // Forced order: slot 2 reads, records and claims task 7 after slot 1 has picked it and before slot 1 records or claims it, so slot 1 must see that claim and move on.
    public function testTwoSlotsThatBothReadTheOrderBeforeEitherClaimsTakeTwoTasks(): void
    {
        $tasks = $this->tasksNumbered(7, 3);
        $slotTwoFirst = function () use ($tasks): void {
            $this->fillFrom(2, $this->source($tasks));
        };

        $this->fillFrom(1, $this->source($tasks, $slotTwoFirst));

        self::assertEquals([3, 7], $this->heldBySlots());
        self::assertSame(['building', 'building'], $this->placesOf(7, 3));
    }

    // Forced order: the task is recorded by slot 2 between slot 1's pick and slot 1's insert, so slot 1's insert meets the unique index on project and task.
    public function testASlotThatAddsATaskAnotherSlotAddedJustNowKeepsOneRow(): void
    {
        $tasks = $this->tasksNumbered(7);
        $recordedBySlotTwo = function (): void {
            $this->tasks()->record('demo', 7);
        };

        $this->fillFrom(1, $this->source($tasks, $recordedBySlotTwo));

        self::assertEquals(1, $this->connection()->fetchOne('SELECT COUNT(*) FROM lane_task WHERE task = 7'));
        self::assertEquals([7], $this->heldBySlots());
    }

    // Forced order: slot 1 holds task 7 and its stale reader still offers 7 to slot 2, so only the unique index on the task refuses it.
    public function testASlotWhoseClaimMeetsATaskAnotherSlotHoldsMovesOnToTheNext(): void
    {
        $this->fill(1, [7]);
        $offeredEvenIfHeld = self::createStub(WorkSource::class);
        $offeredEvenIfHeld->method('nextWork')->willReturnCallback(
            static fn (string $project, WorkerState $worker, array $passedOver): WorkPick => WorkPick::picked(new Task(in_array(7, $passedOver, true) ? 8 : 7, 'Task', null, null)),
        );
        $this->connection()->executeStatement("UPDATE lane_task SET state = 'waiting' WHERE task = 7");

        $this->fillFrom(2, $offeredEvenIfHeld);

        self::assertEquals([7, 8], $this->heldBySlots());
    }

    public function testASecondSlotSkipsATaskWhosePullRequestBranchAnotherSlotHolds(): void
    {
        $tasks = [new Task(7, 'First issue', 42, 'feat/7-first-issue'), new Task(8, 'Second issue', 42, 'feat/7-first-issue'), new Task(9, 'Independent issue', null, null)];

        $this->fillFrom(1, $this->source($tasks));
        $this->fillFrom(2, $this->source($tasks));

        self::assertEquals([7, 9], $this->heldBySlots());
        self::assertSame(['building', 'waiting', 'building'], $this->placesOf(7, 8, 9));
    }

    // Pull requests 42 and 43 target different bases from one head, so building either rewrites the other's branch.
    public function testASecondSlotSkipsATaskWhosePullRequestSharesItsHeadWithOneAnotherSlotHolds(): void
    {
        $tasks = [new Task(7, 'First issue', 42, 'feat/7-shared'), new Task(8, 'Second issue', 43, 'feat/7-shared'), new Task(9, 'Independent issue', null, null)];

        $this->fillFrom(1, $this->source($tasks));
        $this->fillFrom(2, $this->source($tasks));

        self::assertEquals([7, 9], $this->heldBySlots());
    }

    public function testTwoSlotsTakeTwoReworksWhoseHeadsDiffer(): void
    {
        $tasks = [new Task(7, 'First issue', 42, 'feat/7-first'), new Task(8, 'Second issue', 43, 'feat/8-second')];

        $this->fillFrom(1, $this->source($tasks));
        $this->fillFrom(2, $this->source($tasks));

        self::assertEquals([7, 8], $this->heldBySlots());
    }

    // SQLite's NOCASE stands in for the default MySQL and MariaDB collation, because the unique index compares branches under it and this suite runs on SQLite only.
    public function testTwoSlotsTakeTwoReworksWhoseHeadsDifferOnlyInCaseUnderACaseInsensitiveCollation(): void
    {
        $tasks = [new Task(7, 'First issue', 42, 'fix/API'), new Task(8, 'Second issue', 43, 'fix/api')];

        $this->fillFrom(1, $this->source($tasks));
        $this->fillFrom(2, $this->source($tasks));

        self::assertCount(2, $this->connection()->fetchFirstColumn('SELECT DISTINCT branch COLLATE NOCASE FROM build_slot'));
    }

    // A long head is held by its digest like any other, so two such heads that differ only past the column's length still differ.
    public function testTwoSlotsTakeTwoReworksWhoseLongHeadsDifferOnlyAtTheEnd(): void
    {
        $long = 'feat/7-'.str_repeat('x', 300);
        $tasks = [new Task(7, 'First issue', 42, $long.'a'), new Task(8, 'Second issue', 43, $long.'b')];

        $this->fillFrom(1, $this->source($tasks));
        $this->fillFrom(2, $this->source($tasks));

        self::assertEquals([7, 8], $this->heldBySlots());
    }

    public function testASecondSlotSkipsATaskWhoseLongHeadAnotherSlotHolds(): void
    {
        $long = 'feat/7-'.str_repeat('x', 300);
        $tasks = [new Task(7, 'First issue', 42, $long), new Task(8, 'Second issue', 43, $long), new Task(9, 'Independent issue', null, null)];

        $this->fillFrom(1, $this->source($tasks));
        $this->fillFrom(2, $this->source($tasks));

        self::assertEquals([7, 9], $this->heldBySlots());
    }

    public function testASlotMovesOnToTheNextTaskWhenTheFirstIsAlreadyBuilding(): void
    {
        $this->fill(1, [7]);

        $this->fill(2, [7, 8]);

        self::assertEquals([7, 8], $this->heldBySlots());
    }

    public function testATaskTheWorkSourceDoesNotPickIsNeverTaken(): void
    {
        $refused = self::createStub(WorkSource::class);
        $refused->method('nextWork')->willReturn(WorkPick::nothing(NothingPicked::TrustNotChecked));

        $this->fillFrom(1, $refused);

        self::assertSame([], $this->heldBySlots());
        self::assertEquals(0, $this->connection()->fetchOne('SELECT COUNT(*) FROM lane_task'));
    }

    public function testASlotStaysFreeWhenTheSourceOffersAPassedOverTaskAgain(): void
    {
        $this->fill(1, [7]);
        $stuck = self::createStub(WorkSource::class);
        $stuck->method('nextWork')->willReturn(WorkPick::picked(new Task(7, 'Task 7', null, null)));

        $this->fillFrom(2, $stuck);

        self::assertTrue($this->slots()->isFree(2));
    }

    public function testATaskStaysWaitingWhenEverySlotIsBusy(): void
    {
        $this->fill(1, [7]);
        $this->fill(2, [8]);

        $this->fill(1, [9]);
        $this->fill(2, [9]);

        self::assertSame(['unseen'], $this->placesOf(9));
        self::assertEquals([7, 8], $this->heldBySlots());
    }

    public function testASlotBeyondTheConfiguredCountTakesNothing(): void
    {
        $this->fill(3, [7]);

        self::assertSame([], $this->heldBySlots());
    }

    // Slot 32768, because it is the first number a small integer column refuses on PostgreSQL and the configuration sets no such limit.
    public function testASlotNumberedAboveASmallIntegerTakesATask(): void
    {
        $handler = new FillBuildSlotHandler(
            $this->source($this->tasksNumbered(7)),
            $this->slots(),
            $this->tasks(),
            $this->manager(),
            self::getContainer()->get('state_machine.lane_task'),
            32768,
        );

        $handler(new FillBuildSlot('demo', 32768));

        self::assertEquals(32768, $this->connection()->fetchOne('SELECT number FROM build_slot WHERE task IS NOT NULL'));
    }

    public function testASlotTakesNothingWhenTheOrderIsEmpty(): void
    {
        $this->fill(1, []);

        self::assertSame([], $this->heldBySlots());
        self::assertTrue($this->slots()->isFree(1));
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
        $this->fillFrom($slot, $this->source($this->tasksNumbered(...$order)));
    }

    /**
     * @return list<Task>
     */
    private function tasksNumbered(int ...$numbers): array
    {
        return array_values(array_map(static fn (int $number): Task => new Task($number, 'Task '.$number, null, null), $numbers));
    }

    // The hook runs after the first pick is made and before it is returned, because that is the gap a second slot can fill in production.
    /**
     * @param list<Task> $tasks
     */
    private function source(array $tasks, ?Closure $afterFirstPick = null): WorkSource
    {
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(static function (string $project, WorkerState $worker, array $passedOver) use ($tasks, &$afterFirstPick): WorkPick {
            $next = array_find($tasks, static fn (Task $task): bool => !in_array($task->number, $passedOver, true));
            if ($afterFirstPick instanceof Closure) {
                $hook = $afterFirstPick;
                $afterFirstPick = null;
                $hook();
            }

            return $next instanceof Task ? WorkPick::picked($next) : WorkPick::nothing(NothingPicked::NoTaskReady);
        });

        return $source;
    }

    private function fillFrom(int $slot, WorkSource $source): void
    {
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
        $this->manager()->clear();

        return array_values(array_map(fn (int $number): string => $this->manager()->getRepository(LaneTask::class)->findOneBy(['task' => $number])?->place() ?? 'unseen', $numbers));
    }

    /**
     * @return list<mixed>
     */
    private function heldBySlots(): array
    {
        return $this->connection()->fetchFirstColumn('SELECT l.task FROM build_slot b JOIN lane_task l ON l.id = b.task ORDER BY b.number');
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
