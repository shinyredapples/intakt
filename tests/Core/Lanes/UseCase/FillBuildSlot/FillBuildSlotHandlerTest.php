<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Contract\LanesServices;
use Intakt\Core\Lanes\Domain\Branch;
use Intakt\Core\Lanes\Domain\BuildSlot;
use Intakt\Core\Lanes\Domain\BuildStart;
use Intakt\Core\Lanes\Domain\Candidate;
use Intakt\Core\Lanes\Domain\LaneTask;
use Intakt\Core\Lanes\Domain\LaneTaskState;
use Intakt\Core\Lanes\Domain\LaneTaskTransition;
use Intakt\Core\Lanes\Domain\ProjectAdmission;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\BuildStarts;
use Intakt\Core\Lanes\Infrastructure\LaneTaskMarkingStore;
use Intakt\Core\Lanes\Infrastructure\LaneTasks;
use Intakt\Core\Lanes\Infrastructure\LaneTaskStateMachine;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\AdmissionBusy;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\AdmissionOrderOutdated;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlot;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlotHandler;
use Intakt\Plugin\WorkSource\Contract\NothingPicked;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\TaskPriority;
use Intakt\Plugin\WorkSource\Contract\WorkerState;
use Intakt\Plugin\WorkSource\Contract\WorkPick;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Workflow\WorkflowInterface;

#[Group('persistence')]
#[CoversClass(FillBuildSlotHandler::class)]
#[CoversClass(BuildSlots::class)]
#[CoversClass(LaneTasks::class)]
#[CoversClass(BuildSlot::class)]
#[CoversClass(Branch::class)]
#[CoversClass(BuildStarts::class)]
#[CoversClass(BuildStart::class)]
#[UsesClass(ProjectAdmission::class)]
#[UsesClass(Candidate::class)]
#[UsesClass(AdmissionOrderOutdated::class)]
#[UsesClass(AdmissionBusy::class)]
#[UsesClass(FillBuildSlot::class)]
#[UsesClass(LaneTask::class)]
#[UsesClass(LaneTaskState::class)]
#[UsesClass(LaneTaskTransition::class)]
#[UsesClass(LaneTaskStateMachine::class)]
#[UsesClass(LaneTaskMarkingStore::class)]
final class FillBuildSlotHandlerTest extends KernelTestCase
{
    private MockClock $clock;

    private LockFactory $locks;

    /** @var list<string> */
    private array $asked = [];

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
            static fn (string $project, WorkerState $worker, array $passedOver): WorkPick => WorkPick::picked(new Task(in_array(7, $passedOver, true) ? 8 : 7, 'Task', null, null, TaskPriority::Normal)),
        );
        $this->connection()->executeStatement("UPDATE lane_task SET state = 'waiting' WHERE task = 7");

        $this->fillFrom(2, $offeredEvenIfHeld);

        self::assertEquals([7, 8], $this->heldBySlots());
    }

    public function testASecondSlotSkipsATaskWhosePullRequestBranchAnotherSlotHolds(): void
    {
        $tasks = [new Task(7, 'First issue', 42, 'feat/7-first-issue', TaskPriority::Normal), new Task(8, 'Second issue', 42, 'feat/7-first-issue', TaskPriority::Normal), new Task(9, 'Independent issue', null, null, TaskPriority::Normal)];

        $this->fillFrom(1, $this->source($tasks));
        $this->fillFrom(2, $this->source($tasks));

        self::assertEquals([7, 9], $this->heldBySlots());
        self::assertSame(['building', 'waiting', 'building'], $this->placesOf(7, 8, 9));
    }

    // Pull requests 42 and 43 target different bases from one head, so building either rewrites the other's branch.
    public function testASecondSlotSkipsATaskWhosePullRequestSharesItsHeadWithOneAnotherSlotHolds(): void
    {
        $tasks = [new Task(7, 'First issue', 42, 'feat/7-shared', TaskPriority::Normal), new Task(8, 'Second issue', 43, 'feat/7-shared', TaskPriority::Normal), new Task(9, 'Independent issue', null, null, TaskPriority::Normal)];

        $this->fillFrom(1, $this->source($tasks));
        $this->fillFrom(2, $this->source($tasks));

        self::assertEquals([7, 9], $this->heldBySlots());
    }

    public function testTwoSlotsTakeTwoReworksWhoseHeadsDiffer(): void
    {
        $tasks = [new Task(7, 'First issue', 42, 'feat/7-first', TaskPriority::Normal), new Task(8, 'Second issue', 43, 'feat/8-second', TaskPriority::Normal)];

        $this->fillFrom(1, $this->source($tasks));
        $this->fillFrom(2, $this->source($tasks));

        self::assertEquals([7, 8], $this->heldBySlots());
    }

    public function testTwoSlotsTakeTwoReworksWhoseHeadsDifferOnlyInCase(): void
    {
        $tasks = [new Task(7, 'First issue', 42, 'fix/API', TaskPriority::Normal), new Task(8, 'Second issue', 43, 'fix/api', TaskPriority::Normal)];

        $this->fillFrom(1, $this->source($tasks));
        $this->fillFrom(2, $this->source($tasks));

        self::assertEquals([7, 8], $this->heldBySlots());
    }

    // A long head is held by its digest like any other, so two such heads that differ only past the column's length still differ.
    public function testTwoSlotsTakeTwoReworksWhoseLongHeadsDifferOnlyAtTheEnd(): void
    {
        $long = 'feat/7-'.str_repeat('x', 300);
        $tasks = [new Task(7, 'First issue', 42, $long.'a', TaskPriority::Normal), new Task(8, 'Second issue', 43, $long.'b', TaskPriority::Normal)];

        $this->fillFrom(1, $this->source($tasks));
        $this->fillFrom(2, $this->source($tasks));

        self::assertEquals([7, 8], $this->heldBySlots());
    }

    public function testASecondSlotSkipsATaskWhoseLongHeadAnotherSlotHolds(): void
    {
        $long = 'feat/7-'.str_repeat('x', 300);
        $tasks = [new Task(7, 'First issue', 42, $long, TaskPriority::Normal), new Task(8, 'Second issue', 43, $long, TaskPriority::Normal), new Task(9, 'Independent issue', null, null, TaskPriority::Normal)];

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
        $stuck->method('nextWork')->willReturn(WorkPick::picked(new Task(7, 'Task 7', null, null, TaskPriority::Normal)));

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

    public function testAnotherFillOfATakenSlotAsksNoProjectForWork(): void
    {
        $this->fill(1, [7]);
        $source = $this->createMock(WorkSource::class);
        $source->expects(self::never())->method('nextWork');

        $this->fillFrom(1, $source, ['demo' => 20, 'other' => 20]);

        self::assertEquals([7], $this->heldBySlots());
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
            $this->starts(),
            $this->manager(),
            $this->locks,
            self::getContainer()->get('state_machine.lane_task'),
            32768,
            ['demo' => 20],
        );

        $handler(new FillBuildSlot(32768));

        self::assertEquals(32768, $this->connection()->fetchOne('SELECT number FROM build_slot WHERE task IS NOT NULL'));
    }

    public function testASlotTakesNothingWhenTheOrderIsEmpty(): void
    {
        $this->fill(1, []);

        self::assertSame([], $this->heldBySlots());
        self::assertTrue($this->slots()->isFree(1));
    }

    public function testAFreeSlotGoesToTheProjectFurthestBelowItsWeeklyShare(): void
    {
        $this->startedThisWeek('alpha', 2);
        $this->startedThisWeek('beta', 1);

        $this->fillFrom(1, $this->sourceOf(['alpha' => $this->tasksNumbered(7), 'beta' => $this->tasksNumbered(9)]), ['alpha' => 60, 'beta' => 40]);

        self::assertSame(['beta#9'], $this->projectsAndTasksInSlots());
    }

    public function testTwoSlotsFilledOneAfterTheOtherGiveEachOfTwoProjectsOneTask(): void
    {
        $tasksOf = ['alpha' => $this->tasksNumbered(7, 8), 'beta' => $this->tasksNumbered(9)];

        $this->fillFrom(1, $this->sourceOf($tasksOf), ['alpha' => 50, 'beta' => 50]);
        $this->fillFrom(2, $this->sourceOf($tasksOf), ['alpha' => 50, 'beta' => 50]);

        self::assertSame(['alpha#7', 'beta#9'], $this->projectsAndTasksInSlots());
        self::assertSame(['alpha' => 1, 'beta' => 1], $this->starts()->thisWeek());
    }

    // Forced order: slot 2 starts alpha's task 7 inside slot 1's first pick, so slot 1 holds a stale pick of alpha and must count the start slot 2 just made.
    public function testTwoSlotsThatBothPickedBeforeEitherClaimedGiveEachOfTwoProjectsOneTask(): void
    {
        $tasksOf = ['alpha' => $this->tasksNumbered(7, 8), 'beta' => $this->tasksNumbered(9)];
        $slotTwoFirst = function () use ($tasksOf): void {
            $this->fillFrom(2, $this->sourceOf($tasksOf), ['alpha' => 50, 'beta' => 50]);
        };

        $this->fillFrom(1, $this->sourceOf($tasksOf, $slotTwoFirst), ['alpha' => 50, 'beta' => 50]);

        self::assertSame(['beta#9', 'alpha#7'], $this->projectsAndTasksInSlots());
    }

    // Forced order, because the row locks of PostgreSQL and MySQL on two different slots let slot 2 fill after slot 1 counted the starts again and before slot 1 recorded its start; only the admission lock keeps both slots from going to alpha.
    public function testASlotThatFillsWhileAnotherSlotClaimsIsRefusedAndThenGivesTheSlotToTheOtherProject(): void
    {
        $tasksOf = ['alpha' => $this->tasksNumbered(7, 8), 'beta' => $this->tasksNumbered(9)];
        $refused = false;
        $slotTwoFills = function () use ($tasksOf, &$refused): void {
            try {
                $this->fillFrom(2, $this->sourceOf($tasksOf), ['alpha' => 50, 'beta' => 50]);
            } catch (AdmissionBusy) {
                $refused = true;
            }
        };

        $this->handler($this->sourceOf($tasksOf), ['alpha' => 50, 'beta' => 50], $slotTwoFills)(new FillBuildSlot(1));
        $this->fillFrom(2, $this->sourceOf($tasksOf), ['alpha' => 50, 'beta' => 50]);

        self::assertSame(['alpha#7', 'beta#9'], $this->projectsAndTasksInSlots());
        self::assertTrue($refused);
    }

    public function testASlotThatFillsAfterAnotherSlotsClaimEndedTakesTheAdmission(): void
    {
        $tasksOf = ['alpha' => $this->tasksNumbered(7), 'beta' => $this->tasksNumbered(9)];

        $this->fillFrom(1, $this->sourceOf($tasksOf), ['alpha' => 50, 'beta' => 50]);
        $this->fillFrom(2, $this->sourceOf($tasksOf), ['alpha' => 50, 'beta' => 50]);

        self::assertTrue($this->locks->createLock(LanesServices::ADMISSION_LOCK)->acquire());
    }

    public function testAProjectWithNothingToBuildLeavesTheFreeSlotToTheOtherProject(): void
    {
        $this->startedThisWeek('beta', 3);

        $this->fillFrom(1, $this->sourceOf(['beta' => $this->tasksNumbered(9)]), ['alpha' => 90, 'beta' => 10]);

        self::assertSame(['beta#9'], $this->projectsAndTasksInSlots());
    }

    public function testAnUrgentTaskTakesTheFreeSlotBeforeTheShareOrder(): void
    {
        $this->startedThisWeek('beta', 3);
        $urgent = new Task(9, 'Urgent', null, null, TaskPriority::Urgent);

        $this->fillFrom(1, $this->sourceOf(['alpha' => $this->tasksNumbered(7), 'beta' => [$urgent]]), ['alpha' => 50, 'beta' => 50]);

        self::assertSame(['beta#9'], $this->projectsAndTasksInSlots());
    }

    public function testAProjectAtShareZeroIsNotAskedForWorkAndBuildsNothing(): void
    {
        $this->fillFrom(1, $this->sourceOf(['alpha' => [new Task(7, 'Urgent', 42, 'fix/7', TaskPriority::Urgent)], 'beta' => $this->tasksNumbered(9)]), ['alpha' => 0, 'beta' => 5]);

        self::assertSame(['beta'], $this->asked);
        self::assertSame(['beta#9'], $this->projectsAndTasksInSlots());
    }

    public function testASlotStaysFreeWhenEveryProjectIsAtShareZero(): void
    {
        $this->fillFrom(1, $this->sourceOf(['alpha' => $this->tasksNumbered(7)]), ['alpha' => 0]);

        self::assertSame([], $this->asked);
        self::assertTrue($this->slots()->isFree(1));
    }

    // A project whose candidate was lost is asked again, the other is not, because every pick may cost forge calls.
    public function testOnlyTheProjectWhoseTaskWasLostIsAskedAgain(): void
    {
        $this->fill(1, [7]);
        $this->connection()->executeStatement("UPDATE lane_task SET state = 'waiting' WHERE task = 7");
        $stale = ['demo' => $this->tasksNumbered(7, 8), 'other' => $this->tasksNumbered(9)];
        $this->startedThisWeek('other', 5);

        $this->fillFrom(2, $this->sourceOf($stale), ['demo' => 50, 'other' => 50]);

        self::assertSame(['demo', 'other', 'demo'], $this->asked);
        self::assertSame(['demo#7', 'demo#8'], $this->projectsAndTasksInSlots());
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-11-25 12:00:00', 'UTC');
        $this->locks = new LockFactory(new InMemoryStore());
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
        return array_values(array_map(static fn (int $number): Task => new Task($number, 'Task '.$number, null, null, TaskPriority::Normal), $numbers));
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

    /**
     * @param array<string, int> $shares
     */
    private function fillFrom(int $slot, WorkSource $source, array $shares = ['demo' => 20]): void
    {
        $this->handler($source, $shares)(new FillBuildSlot($slot));
    }

    // The hook runs once, inside the claim's transaction after the starts were counted again, because that is the gap a second slot can fill on an engine with row locks.
    /**
     * @param array<string, int> $shares
     */
    private function handler(WorkSource $source, array $shares, ?Closure $beforeTheStartIsChecked = null): FillBuildSlotHandler
    {
        $workflow = self::getContainer()->get('state_machine.lane_task');
        self::assertInstanceOf(WorkflowInterface::class, $workflow);
        $interleaved = self::createStub(WorkflowInterface::class);
        $interleaved->method('can')->willReturnCallback(static function (object $task, string $transition) use ($workflow, &$beforeTheStartIsChecked): bool {
            if ($beforeTheStartIsChecked instanceof Closure) {
                $hook = $beforeTheStartIsChecked;
                $beforeTheStartIsChecked = null;
                $hook();
            }

            return $workflow->can($task, $transition);
        });
        $interleaved->method('apply')->willReturnCallback($workflow->apply(...));

        return new FillBuildSlotHandler($source, $this->slots(), $this->tasks(), $this->starts(), $this->manager(), $this->locks, $interleaved, 2, $shares);
    }

    private function startedThisWeek(string $project, int $builds): void
    {
        foreach (range(1, $builds) as $ignored) {
            $this->starts()->record($project);
        }
    }

    // The hook runs once, inside the first pick any project makes, so a test can force another slot's claim between a pick and its claim.
    /**
     * @param array<string, list<Task>> $tasksOf
     */
    private function sourceOf(array $tasksOf, ?Closure $afterFirstPick = null): WorkSource
    {
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(function (string $project, WorkerState $worker, array $passedOver) use ($tasksOf, &$afterFirstPick): WorkPick {
            $this->asked[] = $project;
            $next = array_find($tasksOf[$project] ?? [], static fn (Task $task): bool => !in_array($task->number, $passedOver, true));
            if ($afterFirstPick instanceof Closure) {
                $hook = $afterFirstPick;
                $afterFirstPick = null;
                $hook();
            }

            return $next instanceof Task ? WorkPick::picked($next) : WorkPick::nothing(NothingPicked::NoTaskReady);
        });

        return $source;
    }

    /**
     * @return list<string>
     */
    private function projectsAndTasksInSlots(): array
    {
        $slots = [];
        // Joined here, because the engines disagree on what || means.
        foreach ($this->connection()->fetchAllNumeric('SELECT b.project, l.task FROM build_slot b JOIN lane_task l ON l.id = b.task ORDER BY b.number') as [$project, $task]) {
            self::assertIsString($project);
            self::assertIsNumeric($task);
            $slots[] = $project.'#'.$task;
        }

        return $slots;
    }

    private function starts(): BuildStarts
    {
        return new BuildStarts($this->connection(), $this->clock);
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
