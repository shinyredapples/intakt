<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Lanes\Contract\HeadWait;
use Intakt\Core\Lanes\Domain\Branch;
use Intakt\Core\Lanes\Domain\BuildSlot;
use Intakt\Core\Lanes\Domain\BuildStart;
use Intakt\Core\Lanes\Domain\LaneTask;
use Intakt\Core\Lanes\Domain\LaneTaskState;
use Intakt\Core\Lanes\Domain\LaneTaskTransition;
use Intakt\Core\Lanes\Domain\ProjectsWithAShare;
use Intakt\Core\Lanes\Domain\ReviewCap;
use Intakt\Core\Lanes\Domain\ShareStanding;
use Intakt\Core\Lanes\Domain\WeeklyStarts;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\BuildStarts;
use Intakt\Core\Lanes\Infrastructure\LaneTaskMarkingStore;
use Intakt\Core\Lanes\Infrastructure\LaneTasks;
use Intakt\Core\Lanes\Infrastructure\LaneTaskStateMachine;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\BuildAdmission;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\Claim;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlot;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlotHandler;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\SlotStillOutranked;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\UrgentWork;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\Walk;
use Intakt\Plugin\WorkSource\Contract\NothingPicked;
use Intakt\Plugin\WorkSource\Contract\PassedOverTasks;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\TaskPriority;
use Intakt\Plugin\WorkSource\Contract\WorkerState;
use Intakt\Plugin\WorkSource\Contract\WorkPick;
use Intakt\Plugin\WorkSource\Contract\WorkQueue;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Budget\HoldsInMemory;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Exception\RecoverableExceptionInterface;
use Symfony\Component\Uid\Uuid;
use ValueError;

#[Group('persistence')]
#[CoversClass(FillBuildSlotHandler::class)]
#[CoversClass(BuildAdmission::class)]
#[UsesClass(ReviewCap::class)]
#[UsesClass(HeadWait::class)]
#[UsesClass(SharedHold::class)]
#[CoversClass(Claim::class)]
#[CoversClass(SlotStillOutranked::class)]
#[CoversClass(Walk::class)]
#[CoversClass(UrgentWork::class)]
#[CoversClass(ProjectsWithAShare::class)]
#[UsesClass(Task::class)]
#[UsesClass(WorkQueue::class)]
#[CoversClass(BuildSlots::class)]
#[CoversClass(LaneTasks::class)]
#[CoversClass(BuildSlot::class)]
#[CoversClass(Branch::class)]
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
final class FillBuildSlotHandlerTest extends KernelTestCase
{
    private const string WEDNESDAY = '2026-12-02 10:00:00';

    private int $slotCount = 2;

    private HoldsInMemory $holds;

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
        $source = $this->source($this->tasksNumbered(7));
        $handler = new FillBuildSlotHandler(
            $source,
            $this->slots(),
            $this->tasks(),
            $this->starts(),
            $this->manager(),
            self::getContainer()->get('state_machine.lane_task'),
            32768,
            ['demo' => 100],
            new MockClock($this->utc(self::WEDNESDAY)),
            $this->admission(),
            new UrgentWork($source),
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

    public function testAFreeSlotTakesTheTaskOfTheProjectFurthestBehindItsWeeklyShare(): void
    {
        $this->recordStarts('alpha', 'alpha', 'beta');

        $this->fillAmong(1, $this->sourceByProject(['alpha' => $this->tasksNumbered(7), 'beta' => $this->tasksNumbered(8)]), ['alpha' => 60, 'beta' => 40]);

        self::assertEquals([8], $this->heldBySlots());
        self::assertSame([2, 2], $this->startsThisWeekOf('alpha', 'beta'));
    }

    public function testAProjectWithNothingToBuildLeavesTheSlotToTheNextProjectInTheShareOrder(): void
    {
        $this->recordStarts('alpha');

        $this->fillAmong(1, $this->sourceByProject(['alpha' => $this->tasksNumbered(7), 'beta' => []]), ['alpha' => 50, 'beta' => 50]);

        self::assertEquals([7], $this->heldBySlots());
        self::assertSame([2, 0], $this->startsThisWeekOf('alpha', 'beta'));
    }

    public function testAProjectAtShareZeroIsNeverAskedForWork(): void
    {
        $asked = [];
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(static function (string $project) use (&$asked): WorkPick {
            $asked[] = $project;

            return WorkPick::picked(new Task('alpha' === $project ? 7 : 8, 'Task', null, null));
        });

        $this->fillAmong(1, $source, ['alpha' => 0, 'beta' => 50]);

        self::assertSame(['beta'], $asked);
        self::assertEquals([8], $this->heldBySlots());
    }

    public function testEachContenderIsAskedOnceInAWalkAndItsFirstPickIsClaimedWithoutAskingAgain(): void
    {
        $this->recordStarts('beta');
        $asked = [];
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(static function (string $project) use (&$asked): WorkPick {
            $asked[] = $project;

            return WorkPick::picked(new Task('alpha' === $project ? 7 : 8, 'Task', null, null));
        });

        $this->fillAmong(1, $source, ['alpha' => 50, 'beta' => 50]);

        self::assertSame(['alpha', 'beta'], $asked);
        self::assertEquals([7], $this->heldBySlots());
    }

    public function testAFillOfASlotAlreadyTakenAsksNoProjectForWork(): void
    {
        $shares = ['alpha' => 50, 'beta' => 50];
        $this->fillAmong(1, $this->sourceByProject(['alpha' => $this->tasksNumbered(7)]), $shares);
        $asked = [];
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(static function (string $project) use (&$asked): WorkPick {
            $asked[] = $project;

            return WorkPick::picked(new Task(8, 'Task', null, null));
        });

        $this->fillAmong(1, $source, $shares);

        self::assertSame([], $asked);
        self::assertEquals([7], $this->heldBySlots());
    }

    public function testAnUrgentTaskOfTheProjectAheadOfItsShareTakesTheFreeSlotBeforeTheProjectBehind(): void
    {
        $this->recordStarts('alpha', 'alpha');

        $this->fillAmong(1, $this->sourceByProject(['alpha' => [$this->urgent(7)], 'beta' => $this->tasksNumbered(8)]), ['alpha' => 50, 'beta' => 50]);

        self::assertEquals([7], $this->heldBySlots());
        self::assertSame([3, 0], $this->startsThisWeekOf('alpha', 'beta'));
    }

    public function testAHighPriorityTaskOfTheProjectAheadOfItsShareWaitsForTheShareOrder(): void
    {
        $this->recordStarts('alpha', 'alpha');

        $this->fillAmong(1, $this->sourceByProject(['alpha' => [new Task(7, 'Task 7', null, null, TaskPriority::High)], 'beta' => $this->tasksNumbered(8)]), ['alpha' => 50, 'beta' => 50]);

        self::assertEquals([8], $this->heldBySlots());
        self::assertSame([2, 1], $this->startsThisWeekOf('alpha', 'beta'));
    }

    public function testTwoProjectsOfferingUrgentTasksAreOrderedByTheirShareStanding(): void
    {
        $this->recordStarts('alpha', 'alpha');

        $this->fillAmong(1, $this->sourceByProject(['alpha' => [$this->urgent(7)], 'beta' => [$this->urgent(8)], 'gamma' => $this->tasksNumbered(9)]), ['alpha' => 50, 'beta' => 50, 'gamma' => 50]);

        self::assertEquals([8], $this->heldBySlots());
    }

    public function testTwoSlotsTakeTheUrgentTaskFirstAndThenTheShareOrder(): void
    {
        $this->recordStarts('alpha', 'alpha');
        $byProject = ['alpha' => [$this->urgent(7), new Task(9, 'Task 9', null, null)], 'beta' => $this->tasksNumbered(8, 10)];

        $this->fillAmong(1, $this->sourceByProject($byProject), ['alpha' => 50, 'beta' => 50]);
        $this->fillAmong(2, $this->sourceByProject($byProject), ['alpha' => 50, 'beta' => 50]);

        self::assertEquals([7, 8], $this->heldBySlots());
        self::assertSame([3, 1], $this->startsThisWeekOf('alpha', 'beta'));
    }

    // Forced order: another slot takes alpha's urgent task 7 after the walk asked alpha and before it claims, so alpha's next task is normal work and must not take the slot while beta still offers urgent work, although alpha stands ahead of beta.
    public function testAProjectWhoseUrgentTaskAnotherSlotTookLeavesTheSlotToTheProjectStillOfferingUrgentWork(): void
    {
        $this->recordStarts('beta', 'beta');
        $slotTwoTakesSeven = function (): void {
            $this->fillAmong(2, $this->sourceByProject(['alpha' => [$this->urgent(7)]]), ['alpha' => 100]);
        };

        $this->fillAmong(1, $this->sourceByProject(['alpha' => [$this->urgent(7), new Task(9, 'Task 9', null, null)], 'beta' => [$this->urgent(8)]], $slotTwoTakesSeven), ['alpha' => 50, 'beta' => 50]);

        self::assertEquals([8, 7], $this->heldBySlots());
        self::assertSame(['building', 'unseen', 'building'], $this->placesOf(7, 9, 8));
    }

    // Forced order: as above, but beta offers only normal work, so alpha's next task competes in the share order and takes the slot, because alpha still stands ahead.
    public function testAProjectWhoseUrgentTaskAnotherSlotTookTakesTheSlotWithItsNextTaskWhenNoOtherUrgentWorkWaits(): void
    {
        $this->recordStarts('beta', 'beta');
        $slotTwoTakesSeven = function (): void {
            $this->fillAmong(2, $this->sourceByProject(['alpha' => [$this->urgent(7)]]), ['alpha' => 100]);
        };

        $this->fillAmong(1, $this->sourceByProject(['alpha' => [$this->urgent(7), new Task(9, 'Task 9', null, null)], 'beta' => $this->tasksNumbered(8)], $slotTwoTakesSeven), ['alpha' => 50, 'beta' => 50]);

        self::assertEquals([9, 7], $this->heldBySlots());
    }

    // Slot 2 holds alpha's branch, so alpha's urgent task 8 on the same branch is lost at every claim; each walk picks it again, so alpha must step aside for beta's urgent task within the walk instead of outranking the slot walk after walk.
    public function testAnUrgentTaskOnABranchAnotherSlotHoldsLeavesTheSlotToAnotherProjectsUrgentTask(): void
    {
        $this->recordStarts('beta', 'beta');
        $this->fillAmong(2, $this->sourceByProject(['alpha' => [new Task(7, 'Task 7', 17, 'feat/shared')]]), ['alpha' => 50, 'beta' => 50]);

        $this->fillAmong(1, $this->sourceByProject(['alpha' => [new Task(8, 'Task 8', 18, 'feat/shared', TaskPriority::Urgent), new Task(9, 'Task 9', null, null)], 'beta' => [$this->urgent(10)]]), ['alpha' => 50, 'beta' => 50]);

        self::assertEquals([10, 7], $this->heldBySlots());
    }

    // As above, but slot 3 holds beta's branch too, so beta's urgent task is lost as well and alpha's next normal task takes the slot once no urgent work is left.
    public function testAProjectWhoseUrgentTaskIsBlockedTakesTheSlotWithItsNextTaskOnceNoUrgentWorkIsLeft(): void
    {
        $this->slotCount = 3;
        $this->recordStarts('beta', 'beta');
        $this->fillAmong(2, $this->sourceByProject(['alpha' => [new Task(7, 'Task 7', 17, 'feat/shared')]]), ['alpha' => 50, 'beta' => 50]);
        $this->fillAmong(3, $this->sourceByProject(['beta' => [new Task(11, 'Task 11', 21, 'feat/held')]]), ['alpha' => 50, 'beta' => 50]);

        $this->fillAmong(1, $this->sourceByProject(['alpha' => [new Task(8, 'Task 8', 18, 'feat/shared', TaskPriority::Urgent), new Task(9, 'Task 9', null, null)], 'beta' => [new Task(10, 'Task 10', 20, 'feat/held', TaskPriority::Urgent)]]), ['alpha' => 50, 'beta' => 50]);

        self::assertEquals([9, 7, 11], $this->heldBySlots());
    }

    // As two tests above, with projects named by digits: PHP keys them as integers, so stepping aside must keep each pick with its own project.
    public function testAProjectNamedWithDigitsThatStepsAsideLeavesTheSlotToTheOtherProjectsUrgentTask(): void
    {
        $this->recordStarts('8', '8');
        $this->fillAmong(2, $this->sourceByProject(['7' => [new Task(7, 'Task 7', 17, 'feat/shared')]]), ['7' => 50, '8' => 50]);

        $this->fillAmong(1, $this->sourceByProject(['7' => [new Task(8, 'Task 8', 18, 'feat/shared', TaskPriority::Urgent), new Task(9, 'Task 9', null, null)], '8' => [$this->urgent(10)]]), ['7' => 50, '8' => 50]);

        self::assertEquals([10, 7], $this->heldBySlots());
    }

    public function testAProjectNamedWithDigitsIsAskedByItsName(): void
    {
        $this->fillAmong(1, $this->sourceByProject(['7' => $this->tasksNumbered(3)]), ['7' => 100]);

        self::assertEquals([3], $this->heldBySlots());
        self::assertSame([1], $this->startsThisWeekOf('7'));
    }

    // Forced order: slot 2 takes alpha's task 7 and charges alpha's start after slot 1 read the share order and before slot 1 claims, so alpha is no longer furthest behind when slot 1's claim checks the standing.
    public function testAClaimOutrankedByAStartAfterItsOrderWasReadIsRolledBackAndTheSlotTakesTheOtherProject(): void
    {
        $shares = ['alpha' => 50, 'beta' => 50];
        $slotTwoFirst = function () use ($shares): void {
            $this->fillAmong(2, $this->sourceByProject(['alpha' => $this->tasksNumbered(7), 'beta' => $this->tasksNumbered(8)]), $shares);
        };

        $this->fillAmong(1, $this->sourceByProject(['alpha' => $this->tasksNumbered(7, 9), 'beta' => $this->tasksNumbered(8)], $slotTwoFirst), $shares);

        self::assertEquals([8, 7], $this->heldBySlots());
        self::assertSame(['building', 'waiting', 'building'], $this->placesOf(7, 9, 8));
        self::assertSame([1, 1], $this->startsThisWeekOf('alpha', 'beta'));
    }

    // Forced order: the order is read at 23:59:58 and the standing checked at 23:59:59 on Sunday, and every later reading is Monday, so a second reading for the record would charge the start to the next week.
    public function testAStartIsChargedToTheWeekWhoseStandingAdmittedItWhenTheClockCrossesMidnight(): void
    {
        $this->recordStarts('beta');
        $readings = [$this->utc('2026-12-06 23:59:58'), $this->utc('2026-12-06 23:59:59')];
        $monday = $this->utc('2026-12-07 00:00:00');
        $clock = self::createStub(ClockInterface::class);
        $clock->method('now')->willReturnCallback(static function () use (&$readings, $monday): DateTimeImmutable {
            return array_shift($readings) ?? $monday;
        });

        $this->handler($this->sourceByProject(['alpha' => $this->tasksNumbered(7), 'beta' => $this->tasksNumbered(8)]), ['alpha' => 50, 'beta' => 50], $clock)(new FillBuildSlot('demo', 1));

        self::assertEquals([7], $this->heldBySlots());
        self::assertSame([1, 0], [
            $this->starts()->thisWeek($this->utc('2026-12-06 23:59:59'))->of('alpha'),
            $this->starts()->thisWeek($monday)->of('alpha'),
        ]);
    }

    // Forced order: with one slot, the order is read on Sunday, when alpha's start puts beta first, and the clock turns to Monday while beta is asked, so beta's claim is outranked by the new week, not by another slot.
    public function testTheOnlySlotTakesTheTaskOfTheNewWeeksLeaderWhenTheWeekTurnsDuringThePick(): void
    {
        $clock = new MockClock($this->utc('2026-12-06 23:59:59'));
        $this->starts()->record('alpha', $clock->now());
        $byProject = ['alpha' => $this->tasksNumbered(7), 'beta' => $this->tasksNumbered(8)];
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(static function (string $project) use ($byProject, $clock): WorkPick {
            if ('beta' === $project) {
                $clock->sleep(1);
            }

            return WorkPick::picked($byProject[$project][0]);
        });

        $this->slotCount = 1;

        $this->handler($source, ['alpha' => 50, 'beta' => 50], $clock)(new FillBuildSlot('demo', 1));

        self::assertEquals([7], $this->heldBySlots());
        self::assertSame(1, $this->starts()->thisWeek($clock->now())->of('alpha'));
    }

    // Forced order: once a walk has asked both projects, other slots that were freed and filled again commit two starts of the project the walk asked first, so each walk's claim is outranked; the fill must give the message back while both projects still have work, not acknowledge it with the slot free.
    public function testAFillOutrankedInEveryWalkIsGivenBackToMessengerWithTheSlotFree(): void
    {
        $byProject = ['alpha' => $this->tasksNumbered(7), 'beta' => $this->tasksNumbered(8)];
        $walks = 0;
        $askedFirst = '';
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(function (string $project) use ($byProject, &$walks, &$askedFirst): WorkPick {
            if ('' === $askedFirst) {
                $askedFirst = $project;

                return WorkPick::picked($byProject[$project][0]);
            }

            ++$walks;
            $this->recordStarts($askedFirst, $askedFirst);
            $askedFirst = '';

            return WorkPick::picked($byProject[$project][0]);
        });
        $thrown = null;

        try {
            $this->fillAmong(1, $source, ['alpha' => 50, 'beta' => 50]);
        } catch (SlotStillOutranked $outranked) {
            $thrown = $outranked;
        }

        self::assertInstanceOf(RecoverableExceptionInterface::class, $thrown);
        self::assertSame(3, $walks);
        self::assertSame([], $this->heldBySlots());
        self::assertSame(['waiting', 'waiting'], $this->placesOf(7, 8));
    }

    /**
     * @param list<string> $holds
     */
    #[TestWith([['pause']], 'pause')]
    #[TestWith([['drain']], 'drain')]
    #[TestWith([['pause', 'drain']], 'pause and drain')]
    public function testAPauseOrADrainKeepsBothSlotsFreeAndAsksNoProjectForWork(array $holds): void
    {
        $this->hold(...array_map(SharedHold::from(...), $holds));
        $asked = 0;
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(static function () use (&$asked): WorkPick {
            ++$asked;

            return WorkPick::picked(new Task(7, 'Task', null, null));
        });

        $this->fillFrom(1, $source);
        $this->fillFrom(2, $source);

        self::assertSame(0, $asked);
        self::assertSame([], $this->heldBySlots());
        self::assertSame(['unseen'], $this->placesOf(7));
    }

    public function testAPauseThatEndsNowNoLongerStopsBuildAdmission(): void
    {
        $this->holds->hold(SharedHold::Pause, $this->utc(self::WEDNESDAY));

        $this->fill(1, [7]);

        self::assertEquals([7], $this->heldBySlots());
    }

    // Forced order: the owner pauses after the walk asked for task 7 and before its claim, so the claim must read the holds again under the admission lock.
    public function testAPauseRecordedBetweenThePickAndTheClaimRollsTheClaimBack(): void
    {
        $pausedNow = function (): void {
            $this->hold(SharedHold::Pause);
        };

        $this->fillFrom(1, $this->source($this->tasksNumbered(7), $pausedNow));

        self::assertSame([], $this->heldBySlots());
        self::assertSame(['waiting'], $this->placesOf(7));
        self::assertSame([0], $this->startsThisWeekOf('demo'));
    }

    public function testAFullReviewCapKeepsANormalTaskFromStarting(): void
    {
        $this->headsInFlight(HeadWait::ForReviewer, HeadWait::InReview);

        $this->fill(1, [7]);

        self::assertSame([], $this->heldBySlots());
        self::assertSame(['unseen'], $this->placesOf(7));
    }

    // A full cap is the state the cap exists for, so a fill then reads each project's queue once and asks the source only for its urgent work, instead of asking for and recording every normal task in turn.
    public function testAFullReviewCapAsksAProjectOfNormalTasksOnceForItsQueueAndRecordsNone(): void
    {
        $this->headsInFlight(HeadWait::ForReviewer, HeadWait::InReview);
        $asked = 0;
        $listed = 0;
        $tasks = $this->tasksNumbered(...range(1, 30));
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(static function (string $project, WorkerState $worker, PassedOverTasks $passedOver) use ($tasks, &$asked): WorkPick {
            ++$asked;
            $next = array_find($tasks, static fn (Task $task): bool => !$passedOver->contains($task->number));

            return $next instanceof Task ? WorkPick::picked($next) : WorkPick::nothing(NothingPicked::NoTaskReady);
        });
        $source->method('queue')->willReturnCallback(static function () use ($tasks, &$listed): WorkQueue {
            ++$listed;

            return WorkQueue::listed($tasks, []);
        });

        $this->fillFrom(1, $source);

        self::assertSame([2, 1], [$asked, $listed]);
        self::assertSame([], $this->heldBySlots());
        self::assertSame([], $this->connection()->fetchFirstColumn('SELECT task FROM lane_task WHERE task < 100'));
    }

    public function testAnUrgentTaskOnABranchAnotherSlotHoldsAtAFullReviewCapLeavesTheSlotToTheProjectsNextUrgentTask(): void
    {
        $this->fillFrom(2, $this->source([new Task(5, 'Rework', 50, 'feat/shared')]));
        $this->headsInFlight(HeadWait::ForReviewer, HeadWait::InReview);

        $this->fillFrom(1, $this->source([new Task(7, 'Rework', 70, 'issue/7'), new Task(8, 'Urgent rework', 50, 'feat/shared', TaskPriority::Urgent), $this->urgent(9)]));

        self::assertEquals([9, 5], $this->heldBySlots());
        self::assertSame(['unseen', 'waiting', 'building'], $this->placesOf(7, 8, 9));
        self::assertSame([true, false], $this->pastTheReviewCap());
    }

    // Four picks, because a short listing costs one pick per normal task: the walk's, the pass-over's, the one offering task 7 again that ends the pass-over, and the urgent pick that ends the turn.
    public function testAQueueListedShortUnderAFullReviewCapLeavesTheSlotFreeOnceTheSourceOffersAPassedOverTaskAgain(): void
    {
        $this->headsInFlight(HeadWait::ForReviewer, HeadWait::InReview);
        $asked = 0;
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(static function () use (&$asked): WorkPick {
            ++$asked;

            return WorkPick::picked(new Task(7, 'Task 7', null, null));
        });
        $source->method('queue')->willReturn(WorkQueue::incomplete());

        $this->fillFrom(1, $source);

        self::assertSame(4, $asked);
        self::assertSame([], $this->heldBySlots());
        self::assertSame(['unseen'], $this->placesOf(7));
    }

    public function testAnUrgentTaskBehindANormalReworkStartsPastAFullReviewCapWhenTheQueueIsListedShort(): void
    {
        $this->headsInFlight(HeadWait::ForReviewer, HeadWait::InReview);
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(fn (string $project, WorkerState $worker, PassedOverTasks $passedOver): WorkPick => WorkPick::picked($passedOver->contains(7) ? $this->urgent(8) : new Task(7, 'Rework', 70, 'issue/7')));
        $source->method('queue')->willReturn(WorkQueue::incomplete());

        $this->fillFrom(1, $source);

        self::assertEquals([8], $this->heldBySlots());
        self::assertNull($this->tasks()->storedPlaceOf('demo', 7));
        self::assertSame([true], $this->pastTheReviewCap());
    }

    public function testAQueueListedShortUnderAFullReviewCapLeavesTheSlotFreeWhenTheSourceOffersNothingAfterTheNormalTasks(): void
    {
        $this->headsInFlight(HeadWait::ForReviewer, HeadWait::InReview);
        $tasks = $this->tasksNumbered(7, 8);
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(static function (string $project, WorkerState $worker, PassedOverTasks $passedOver) use ($tasks): WorkPick {
            $next = array_find($tasks, static fn (Task $task): bool => !$passedOver->contains($task->number));

            return $next instanceof Task ? WorkPick::picked($next) : WorkPick::nothing(NothingPicked::NoTaskReady);
        });
        $source->method('queue')->willReturn(WorkQueue::incomplete());

        $this->fillFrom(1, $source);

        self::assertSame([], $this->heldBySlots());
        self::assertSame(['unseen', 'unseen'], $this->placesOf(7, 8));
    }

    public function testAReviewCapOneHeadShortOfFullAdmitsANormalTask(): void
    {
        $this->headsInFlight(HeadWait::InReview);

        $this->fill(1, [7]);

        self::assertEquals([7], $this->heldBySlots());
    }

    public function testHeadsWaitingForCiARunnerOrLandingDoNotHoldABuilderAtTheReviewCap(): void
    {
        $this->headsInFlight(HeadWait::ForCi, HeadWait::ForRunner, HeadWait::ForLanding, HeadWait::ForReviewer);

        $this->fill(1, [7]);

        self::assertEquals([7], $this->heldBySlots());
        self::assertSame([false], $this->pastTheReviewCap());
    }

    public function testOneUrgentTaskStartsPastAFullReviewCap(): void
    {
        $this->headsInFlight(HeadWait::ForReviewer, HeadWait::InReview);

        $this->fillFrom(1, $this->source([$this->urgent(7), new Task(8, 'Task 8', null, null)]));

        self::assertEquals([7], $this->heldBySlots());
        self::assertSame([true], $this->pastTheReviewCap());
    }

    public function testASecondUrgentTaskWaitsWhileAnotherSlotHoldsAnUrgentBuildPastTheReviewCap(): void
    {
        $this->headsInFlight(HeadWait::ForReviewer, HeadWait::InReview);
        $this->fillFrom(1, $this->source([$this->urgent(7), $this->urgent(8)]));
        $asked = 0;
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(function () use (&$asked): WorkPick {
            ++$asked;

            return WorkPick::picked($this->urgent(8));
        });

        $this->fillFrom(2, $source);

        self::assertEquals([7], $this->heldBySlots());
        self::assertSame(0, $asked);
    }

    // Forced order: slot 2 starts urgent task 8 past the full cap after slot 1's walk read the lane as admitting and before slot 1 claims urgent task 7, so slot 1's claim must see slot 2's mark under the admission lock.
    public function testTwoUrgentClaimsPastAFullReviewCapStartOnlyTheFirstToCommit(): void
    {
        $this->headsInFlight(HeadWait::ForReviewer, HeadWait::InReview);
        $slotTwoTakesEight = function (): void {
            $this->fillFrom(2, $this->source([$this->urgent(8)]));
        };

        $this->fillFrom(1, $this->source([$this->urgent(7)], $slotTwoTakesEight));

        self::assertEquals([8], $this->heldBySlots());
        self::assertSame(['waiting', 'building'], $this->placesOf(7, 8));
        self::assertSame([false, true], $this->pastTheReviewCap());
    }

    public function testReleasingTheUrgentBuildPastTheReviewCapLetsTheNextUrgentTaskStartPastIt(): void
    {
        $this->headsInFlight(HeadWait::ForReviewer, HeadWait::InReview);
        $urgent = $this->source([$this->urgent(7), $this->urgent(8)]);
        $this->fillFrom(1, $urgent);

        $released = $this->slots()->release(1, 'demo', 7);
        $this->fillFrom(2, $urgent);

        self::assertTrue($released);
        self::assertEquals([8], $this->heldBySlots());
        self::assertSame([false, true], $this->pastTheReviewCap());
    }

    public function testAnUrgentTaskStartedWhileTheReviewCapAdmitsIsNotMarkedPastIt(): void
    {
        $this->headsInFlight(HeadWait::ForReviewer);

        $this->fillFrom(1, $this->source([$this->urgent(7)]));

        self::assertEquals([7], $this->heldBySlots());
        self::assertSame([false], $this->pastTheReviewCap());
    }

    public function testAHeadWaitOutsideTheKnownPhasesFailsTheFillInsteadOfCountingAsNoHead(): void
    {
        $this->headsInFlight(HeadWait::ForReviewer);
        $this->connection()->executeStatement("UPDATE lane_task SET head_wait = 'for_nobody'");

        $this->expectException(ValueError::class);

        $this->fill(1, [7]);
    }

    public function testAnUrgentTaskBehindANormalReworkStartsPastAFullReviewCap(): void
    {
        $this->headsInFlight(HeadWait::ForReviewer, HeadWait::InReview);

        $this->fillFrom(1, $this->source([new Task(7, 'Rework', 70, 'issue/7'), $this->urgent(8)]));

        self::assertEquals([8], $this->heldBySlots());
        self::assertSame(['unseen', 'building'], $this->placesOf(7, 8));
        self::assertSame([true], $this->pastTheReviewCap());
    }

    public function testAFullReviewCapRefusingEveryTaskOfAProjectLeavesTheSlotToAnUrgentTaskBehindAnotherProjectsFirstPick(): void
    {
        $this->headsInFlight(HeadWait::ForReviewer, HeadWait::InReview);
        $this->recordStarts('beta');

        $this->fillAmong(1, $this->sourceByProject(['alpha' => $this->tasksNumbered(7, 8), 'beta' => [...$this->tasksNumbered(9), $this->urgent(10)]]), ['alpha' => 50, 'beta' => 50]);

        self::assertEquals([10], $this->heldBySlots());
        self::assertSame([true], $this->pastTheReviewCap());
    }

    // An image rolled back to the release before the mark existed frees slot 1 without clearing it; that empty slot must not use up the one urgent build past the cap.
    public function testAMarkLeftOnAFreedSlotDoesNotHoldTheNextUrgentTaskAtTheReviewCap(): void
    {
        $this->headsInFlight(HeadWait::ForReviewer, HeadWait::InReview);
        $this->fillFrom(1, $this->source([$this->urgent(7)]));
        $this->connection()->executeStatement('UPDATE build_slot SET task = NULL, project = NULL, branch = NULL WHERE number = 1');

        $this->fillFrom(2, $this->source([$this->urgent(7), $this->urgent(8)]));

        self::assertEquals([8], $this->heldBySlots());
    }

    // The release before the mark existed frees and claims a slot without touching it, and records a start naming no slot, so that start ends the mark.
    public function testAnOrdinaryTaskTheOlderReleaseClaimedOnAMarkedSlotDoesNotHoldTheNextUrgentTaskAtTheReviewCap(): void
    {
        $this->headsInFlight(HeadWait::ForReviewer, HeadWait::InReview);
        $this->fillFrom(1, $this->source([$this->urgent(7)]));
        $this->connection()->executeStatement("UPDATE lane_task SET state = 'parked' WHERE task = 7");
        $this->tasks()->record('demo', 8);
        $this->olderReleaseStarts(1, 8);

        $this->fillFrom(2, $this->source([$this->urgent(9)]));

        self::assertEquals([8, 9], $this->heldBySlots());
    }

    public function testTheSameTaskTheOlderReleaseClaimedAgainOnAMarkedSlotDoesNotHoldTheNextUrgentTaskAtTheReviewCap(): void
    {
        $this->headsInFlight(HeadWait::ForReviewer, HeadWait::InReview);
        $this->fillFrom(1, $this->source([$this->urgent(7)]));
        $this->olderReleaseStarts(1, 7);

        $this->fillFrom(2, $this->source([$this->urgent(7), $this->urgent(8)]));

        self::assertEquals([7, 8], $this->heldBySlots());
    }

    public function testAStartOnAnotherSlotThatNamesItsSlotKeepsTheMarkPastTheReviewCap(): void
    {
        $this->headsInFlight(HeadWait::ForReviewer, HeadWait::InReview);
        $this->fillFrom(1, $this->source([$this->urgent(7)]));
        $this->starts()->record('demo', $this->utc(self::WEDNESDAY), 3);

        $this->fillFrom(2, $this->source([$this->urgent(7), $this->urgent(8)]));

        self::assertEquals([7], $this->heldBySlots());
    }

    public function testAClaimClearsAMarkLeftOnItsFreedSlotForTheTaskItTakes(): void
    {
        $this->slots()->open(1);
        $this->tasks()->record('demo', 7);
        $this->connection()->executeStatement('UPDATE build_slot SET past_review_cap_claim = (SELECT id FROM lane_task WHERE task = 7) WHERE number = 1');

        $this->fill(1, [7]);

        self::assertEquals([7], $this->heldBySlots());
        self::assertSame([false], $this->pastTheReviewCap());
    }

    // Forced order: the owner drains after slot 1's walk asked for task 7 and before its claim, so the claim must read the holds again under the admission lock, and slot 2 then asks for nothing.
    public function testADrainRecordedBetweenThePickAndTheClaimRollsTheClaimBackAndKeepsBothSlotsFree(): void
    {
        $drainedNow = function (): void {
            $this->hold(SharedHold::Drain);
        };

        $this->fillFrom(1, $this->source($this->tasksNumbered(7, 8), $drainedNow));
        $this->fillFrom(2, $this->source($this->tasksNumbered(7, 8)));

        self::assertSame([], $this->heldBySlots());
        self::assertSame(['waiting', 'unseen'], $this->placesOf(7, 8));
        self::assertSame([0], $this->startsThisWeekOf('demo'));
    }

    protected function setUp(): void
    {
        $this->holds = new HoldsInMemory(new MockClock($this->utc(self::WEDNESDAY)));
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

    private function urgent(int $number): Task
    {
        return new Task($number, 'Task '.$number, null, null, TaskPriority::Urgent);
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
        $source->method('queue')->willReturn(WorkQueue::listed($tasks, []));

        return $source;
    }

    private function fillFrom(int $slot, WorkSource $source): void
    {
        $this->fillAmong($slot, $source, ['demo' => 100]);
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

    private function starts(): BuildStarts
    {
        return new BuildStarts($this->manager());
    }

    private function connection(): Connection
    {
        return $this->manager()->getConnection();
    }

    private function manager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function hold(SharedHold ...$holds): void
    {
        foreach ($holds as $hold) {
            $this->holds->hold($hold, $this->utc('2026-12-02 11:00:00'));
        }
    }

    // Numbered from 100, so no head in flight is a task the tests pick.
    private function headsInFlight(HeadWait ...$waits): void
    {
        foreach (array_values($waits) as $index => $wait) {
            $this->connection()->insert(
                'lane_task',
                ['id' => Uuid::v7(), 'project' => 'demo', 'task' => 100 + $index, 'state' => LaneTaskState::Pushed->value, 'head_wait' => $wait->value],
                ['id' => UuidType::NAME],
            );
        }
    }

    /**
     * @return list<bool>
     */
    private function pastTheReviewCap(): array
    {
        $this->manager()->clear();

        return array_map(
            static fn (BuildSlot $slot): bool => $slot->isMarkedPastTheReviewCap(),
            $this->manager()->getRepository(BuildSlot::class)->findBy([], ['number' => 'ASC']),
        );
    }

    // Written as plain statements, because the release before the mark frees and claims a slot without touching the mark, and records a start naming no slot; this release's methods would clear the mark.
    private function olderReleaseStarts(int $slot, int $task): void
    {
        $this->connection()->executeStatement('UPDATE build_slot SET task = NULL, project = NULL, branch = NULL WHERE number = ?', [$slot]);
        $this->connection()->executeStatement("UPDATE lane_task SET state = 'building' WHERE task = ?", [$task]);
        $this->connection()->executeStatement("UPDATE build_slot SET task = (SELECT id FROM lane_task WHERE task = ?), project = 'demo', branch = ? WHERE number = ?", [$task, 'issue/'.$task, $slot]);
        $this->starts()->record('demo', $this->utc(self::WEDNESDAY));
    }

    private function recordStarts(string ...$projects): void
    {
        foreach ($projects as $project) {
            $this->starts()->record($project, $this->utc(self::WEDNESDAY));
        }
    }

    // The hook runs once, after the first pick of any project is made and before it is returned, because that is the gap another slot can fill in production.
    /**
     * @param array<int|string, list<Task>> $byProject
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
        $source->method('queue')->willReturnCallback(static fn (string $project): WorkQueue => WorkQueue::listed($byProject[$project] ?? [], []));

        return $source;
    }

    /**
     * @param array<int|string, int> $shares
     */
    private function fillAmong(int $slot, WorkSource $source, array $shares): void
    {
        $this->handler($source, $shares, new MockClock($this->utc(self::WEDNESDAY)))(new FillBuildSlot('demo', $slot));
    }

    /**
     * @return list<int>
     */
    private function startsThisWeekOf(string ...$projects): array
    {
        $week = $this->starts()->thisWeek($this->utc(self::WEDNESDAY));

        return array_values(array_map($week->of(...), $projects));
    }

    private function utc(string $moment): DateTimeImmutable
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $moment, new DateTimeZone('UTC'));
        self::assertInstanceOf(DateTimeImmutable::class, $parsed);

        return $parsed;
    }

    /**
     * @param array<int|string, int> $shares
     */
    private function handler(WorkSource $source, array $shares, ClockInterface $clock): FillBuildSlotHandler
    {
        return new FillBuildSlotHandler(
            $source,
            $this->slots(),
            $this->tasks(),
            $this->starts(),
            $this->manager(),
            self::getContainer()->get('state_machine.lane_task'),
            $this->slotCount,
            $shares,
            $clock,
            $this->admission(),
            new UrgentWork($source),
        );
    }

    private function admission(): BuildAdmission
    {
        return new BuildAdmission($this->holds, $this->slots(), $this->tasks(), 2);
    }
}
