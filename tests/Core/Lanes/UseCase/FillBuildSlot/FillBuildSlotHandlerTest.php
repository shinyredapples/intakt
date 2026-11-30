<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Domain\Branch;
use Intakt\Core\Lanes\Domain\BuildSlot;
use Intakt\Core\Lanes\Domain\LaneTask;
use Intakt\Core\Lanes\Domain\LaneTaskState;
use Intakt\Core\Lanes\Domain\LaneTaskTransition;
use Intakt\Core\Lanes\Domain\ShareStanding;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\BuildStarts;
use Intakt\Core\Lanes\Infrastructure\LaneTaskMarkingStore;
use Intakt\Core\Lanes\Infrastructure\LaneTasks;
use Intakt\Core\Lanes\Infrastructure\LaneTaskStateMachine;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\Admission;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\Claim;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlot;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlotHandler;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\ProjectMustStillBeFurthestBehindItsShare;
use Intakt\Plugin\WorkSource\Contract\NothingPicked;
use Intakt\Plugin\WorkSource\Contract\PassedOverTasks;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\WorkerState;
use Intakt\Plugin\WorkSource\Contract\WorkPick;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

#[Group('persistence')]
#[CoversClass(FillBuildSlotHandler::class)]
#[CoversClass(BuildSlots::class)]
#[CoversClass(LaneTasks::class)]
#[CoversClass(BuildSlot::class)]
#[CoversClass(Branch::class)]
#[CoversClass(BuildStarts::class)]
#[CoversClass(Admission::class)]
#[CoversClass(Claim::class)]
#[CoversClass(ProjectMustStillBeFurthestBehindItsShare::class)]
#[UsesClass(ShareStanding::class)]
#[UsesClass(PassedOverTasks::class)]
#[UsesClass(FillBuildSlot::class)]
#[UsesClass(LaneTask::class)]
#[UsesClass(LaneTaskState::class)]
#[UsesClass(LaneTaskTransition::class)]
#[UsesClass(LaneTaskStateMachine::class)]
#[UsesClass(LaneTaskMarkingStore::class)]
final class FillBuildSlotHandlerTest extends KernelTestCase
{
    private const string NOW = '2026-11-25 12:00:00 UTC';
    private const string SUNDAY_NIGHT = '2026-11-29 23:59:59 UTC';
    private const string MONDAY_MORNING = '2026-11-30 00:00:00 UTC';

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
            static fn (string $project, WorkerState $worker, PassedOverTasks $passedOver): WorkPick => WorkPick::picked(new Task($passedOver->contains(7) ? 8 : 7, 'Task', null, null)),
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

    public function testTwoSlotsTakeTwoReworksWhoseHeadsDifferOnlyInCase(): void
    {
        $tasks = [new Task(7, 'First issue', 42, 'fix/API'), new Task(8, 'Second issue', 43, 'fix/api')];

        $this->fillFrom(1, $this->source($tasks));
        $this->fillFrom(2, $this->source($tasks));

        self::assertEquals([7, 8], $this->heldBySlots());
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
            $this->starts(),
            new MockClock(self::NOW),
            $this->manager(),
            self::getContainer()->get('state_machine.lane_task'),
            32768,
            ['demo' => 100],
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

    // Beta goes first although alpha comes first by name and has fewer starts, because beta's three starts per 70 percent are fewer per percent than alpha's two per 30.
    public function testAFreeSlotTakesTheTaskOfTheProjectFurthestBehindItsWeeklyShare(): void
    {
        $this->startedThisWeek('alpha', 2);
        $this->startedThisWeek('beta', 3);

        $this->fillFrom(1, $this->sourceByProject(['alpha' => $this->tasksNumbered(7), 'beta' => $this->tasksNumbered(20)]), ['alpha' => 30, 'beta' => 70]);

        self::assertEquals([20], $this->heldBySlots());
        self::assertSame(['alpha' => 2, 'beta' => 4], $this->startsThisWeek());
    }

    public function testAProjectWithNothingToBuildLeavesItsShareToTheOtherProject(): void
    {
        $this->startedThisWeek('alpha', 5);

        $this->fillFrom(1, $this->sourceByProject(['alpha' => $this->tasksNumbered(7), 'beta' => []]), ['alpha' => 30, 'beta' => 70]);

        self::assertEquals([7], $this->heldBySlots());
    }

    public function testAProjectAtShareZeroIsNeverAdmittedEvenWhenNoOtherProjectHasATask(): void
    {
        $this->fillFrom(1, $this->sourceByProject(['alpha' => $this->tasksNumbered(7), 'beta' => []]), ['alpha' => 0, 'beta' => 100]);

        self::assertSame([], $this->heldBySlots());
        self::assertSame([], $this->startsThisWeek());
    }

    public function testTwoSlotsInTurnTakeOneTaskOfEachOfTwoProjectsWithEqualShares(): void
    {
        $source = $this->sourceByProject(['alpha' => $this->tasksNumbered(7, 8), 'beta' => $this->tasksNumbered(20, 21)]);

        $this->fillFrom(1, $source, ['alpha' => 50, 'beta' => 50]);
        $this->fillFrom(2, $source, ['alpha' => 50, 'beta' => 50]);

        self::assertEquals([7, 20], $this->heldBySlots());
    }

    // Forced order: both slots read alpha first (no starts, first by name); slot 2 starts alpha's task 8 between slot 1's pick of task 7 and its claim. Under the claim's lock, alpha is no longer furthest behind, so slot 1's claim is rolled back and slot 1 takes beta's task.
    public function testOfTwoSlotsThatChoseTheSameProjectTheSecondToClaimTakesTheOtherProjectsTask(): void
    {
        $shares = ['alpha' => 50, 'beta' => 50];
        $slotTwoFirst = function () use ($shares): void {
            $this->fillFrom(2, $this->sourceByProject(['alpha' => $this->tasksNumbered(8)]), $shares);
        };

        $this->fillFrom(1, $this->sourceByProject(['alpha' => $this->tasksNumbered(7), 'beta' => $this->tasksNumbered(20)], $slotTwoFirst), $shares);

        self::assertEquals([20, 8], $this->heldBySlots());
        self::assertSame(['waiting', 'building', 'building'], $this->placesOf(7, 8, 20));
        self::assertSame(['alpha' => 1, 'beta' => 1], $this->startsThisWeek());
    }

    // Forced order: the task is parked between its pick and the claim, so the claim is rolled back.
    public function testAClaimRolledBackBecauseItsTaskCannotStartCountsNoStart(): void
    {
        $parkedMeanwhile = function (): void {
            $this->tasks()->record('demo', 7);
            $this->connection()->executeStatement("UPDATE lane_task SET state = 'parked' WHERE task = 7");
        };

        $this->fillFrom(1, $this->source($this->tasksNumbered(7), $parkedMeanwhile));

        self::assertSame([], $this->heldBySlots());
        self::assertSame([], $this->startsThisWeek());
    }

    // Forced order: the clock passes midnight from Sunday to Monday (UTC) right after the pick, because a claim that read the clock again there would charge its start to a week whose standing never admitted it.
    public function testAClaimAdmittedInTheLastSecondOfTheWeekIsChargedToTheWeekWhoseStandingAdmittedIt(): void
    {
        $this->handlerAt($this->clockCrossingMidnightAfterTheFirstRead(), $this->source($this->tasksNumbered(7)), ['demo' => 100])(new FillBuildSlot('demo', 1));

        self::assertEquals([7], $this->heldBySlots());
        self::assertSame(['demo' => 1], $this->starts()->thisWeek(new MockClock(self::SUNDAY_NIGHT)->now()));
        self::assertSame([], $this->starts()->thisWeek(new MockClock(self::MONDAY_MORNING)->now()));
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
        $source->method('nextWork')->willReturnCallback(static function (string $project, WorkerState $worker, PassedOverTasks $passedOver) use ($tasks, &$afterFirstPick): WorkPick {
            $next = array_find($tasks, static fn (Task $task): bool => !$passedOver->contains($task->number));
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
    private function fillFrom(int $slot, WorkSource $source, array $shares = ['demo' => 100]): void
    {
        $this->handlerAt(new MockClock(self::NOW), $source, $shares)(new FillBuildSlot('demo', $slot));
    }

    // The first read is the last second of Sunday in UTC and every later read is Monday's first, so a second read of the clock during the claim would land in the next week.
    private function clockCrossingMidnightAfterTheFirstRead(): ClockInterface
    {
        $reads = 0;
        $clock = self::createStub(ClockInterface::class);
        $clock->method('now')->willReturnCallback(static function () use (&$reads): DateTimeImmutable {
            ++$reads;

            return new MockClock(1 === $reads ? self::SUNDAY_NIGHT : self::MONDAY_MORNING)->now();
        });

        return $clock;
    }

    /**
     * @param array<string, int> $shares
     */
    private function handlerAt(ClockInterface $clock, WorkSource $source, array $shares): FillBuildSlotHandler
    {
        return new FillBuildSlotHandler(
            $source,
            $this->slots(),
            $this->tasks(),
            $this->starts(),
            $clock,
            $this->manager(),
            self::getContainer()->get('state_machine.lane_task'),
            2,
            $shares,
        );
    }

    private function startedThisWeek(string $project, int $times): void
    {
        for ($start = 0; $start < $times; ++$start) {
            $this->starts()->record($project, new MockClock(self::NOW)->now());
        }
    }

    // Each project's tasks in its own order, because a pick never crosses projects; the hook runs once, after the first pick of the first project asked.
    /**
     * @param array<string, list<Task>> $byProject
     */
    private function sourceByProject(array $byProject, ?Closure $afterFirstPick = null): WorkSource
    {
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(static function (string $project, WorkerState $worker, PassedOverTasks $passedOver) use ($byProject, &$afterFirstPick): WorkPick {
            $next = array_find($byProject[$project] ?? [], static fn (Task $task): bool => !$passedOver->contains($task->number));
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
     * @return array<array-key, int>
     */
    private function startsThisWeek(): array
    {
        return $this->starts()->thisWeek(new MockClock(self::NOW)->now());
    }

    private function starts(): BuildStarts
    {
        return new BuildStarts($this->connection());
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
