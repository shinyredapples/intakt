<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Core\Lanes\Contract\ClaimStanding;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Intakt\Core\Lanes\Domain\Branch;
use Intakt\Core\Lanes\Domain\BuildSlot;
use Intakt\Core\Lanes\Domain\BuildStart;
use Intakt\Core\Lanes\Domain\LaneTask;
use Intakt\Core\Lanes\Domain\LaneTaskState;
use Intakt\Core\Lanes\Domain\LaneTaskTransition;
use Intakt\Core\Lanes\Domain\ProjectsWithAShare;
use Intakt\Core\Lanes\Domain\ShareStanding;
use Intakt\Core\Lanes\Domain\WeeklyStarts;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\BuildStarts;
use Intakt\Core\Lanes\Infrastructure\LaneTaskMarkingStore;
use Intakt\Core\Lanes\Infrastructure\LaneTasks;
use Intakt\Core\Lanes\Infrastructure\LaneTaskStateMachine;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\Infrastructure\SlotHeldClaims;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\Claim;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\ClaimedBuildQueue;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlot;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlotHandler;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\ReviewCapAdmission;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\RolledBackClaim;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\SlotStillOutranked;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\Walk;
use Intakt\Core\Lanes\UseCase\ReleaseBuildSlot\ReleaseBuildSlot;
use Intakt\Core\Lanes\UseCase\ReleaseBuildSlot\ReleaseBuildSlotHandler;
use Intakt\Plugin\WorkSource\Contract\NothingPicked;
use Intakt\Plugin\WorkSource\Contract\PassedOverTasks;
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
use Psr\Log\NullLogger;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Exception\RecoverableExceptionInterface;
use Symfony\Component\Messenger\Exception\TransportException;

#[Group('persistence')]
#[CoversClass(FillBuildSlotHandler::class)]
#[UsesClass(ClaimedBuildQueue::class)]
#[CoversClass(Claim::class)]
#[CoversClass(SlotStillOutranked::class)]
#[CoversClass(Walk::class)]
#[CoversClass(ProjectsWithAShare::class)]
#[UsesClass(Task::class)]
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
#[UsesClass(BuildClaimedTask::class)]
#[UsesClass(SlotHeldClaims::class)]
#[UsesClass(ReleaseBuildSlot::class)]
#[UsesClass(ReleaseBuildSlotHandler::class)]
#[UsesClass(ReviewCapAdmission::class)]
#[UsesClass(ReviewLaneHeads::class)]
final class FillBuildSlotHandlerTest extends KernelTestCase
{
    private const string WEDNESDAY = '2026-12-02 10:00:00';

    private int $slotCount = 2;

    private QueuedBuilds $builds;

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
            $this->reviewCap(),
            HeadsInFlightChecks::off($source, ['demo' => 100]),
            $this->builds,
            new RolledBackClaim(self::getContainer()->get(ManagerRegistry::class)),
            NoHolds::forBuilds(),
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

    public function testATakenClaimQueuesExactlyOneBuildOfThatTaskInThatSlotAfterTheClaimCommitted(): void
    {
        $this->fill(2, [7, 3]);

        self::assertSame([['demo', 7, 2]], $this->builds->claims());
        self::assertSame([false], $this->builds->sentInATransaction);
        // The fill's clock, so a copy of the message tells this claim from a later one of the same task.
        self::assertEquals($this->utc(self::WEDNESDAY), $this->builds->messages[0]->claimedAt ?? null);
    }

    // The check a queued build makes before it starts (BuildClaimedTaskHandler): the slot holds the claim the fill took, and no longer once it was released, so the build of a released claim builds nothing.
    public function testTheClaimAFillTookIsHeldUntilItsSlotIsReleased(): void
    {
        $this->fill(2, [7]);
        $claimedAt = $this->builds->messages[0]->claimedAt;
        $claims = $this->heldClaims(true);

        self::assertEquals($this->vouched(), $claims->standingOf(new SlotClaim('demo', 7, 2, $claimedAt)));
        self::assertSame(ClaimStanding::Released, $claims->standingOf(new SlotClaim('demo', 7, 1, $claimedAt)));
        self::assertSame(ClaimStanding::Released, $claims->standingOf(new SlotClaim('other', 7, 2, $claimedAt)));

        self::assertTrue($this->slots()->release(2, 'demo', 7));

        self::assertSame(ClaimStanding::Released, $claims->standingOf(new SlotClaim('demo', 7, 2, $claimedAt)));
    }

    // Microseconds apart, because an old copy of the message names its own claim's moment exactly, and the same task claimed again in the same slot is another claim.
    public function testAnOldBuildMessageDoesNotHoldTheSameTaskClaimedAgainInItsSlot(): void
    {
        $this->tasks()->record('demo', 7);
        $this->slots()->open(2);
        $first = $this->utc(self::WEDNESDAY);
        $again = $first->modify('+250 microseconds');
        self::assertTrue($this->slots()->claim(Branch::of('demo', 7, null), new SlotClaim('demo', 7, 2, $first)));
        self::assertTrue($this->slots()->release(2, 'demo', 7));
        self::assertTrue($this->slots()->claim(Branch::of('demo', 7, null), new SlotClaim('demo', 7, 2, $again)));
        $claims = $this->heldClaims(true);

        self::assertSame(ClaimStanding::Released, $claims->standingOf(new SlotClaim('demo', 7, 2, $first)));
        self::assertEquals($this->vouched(), $claims->standingOf(new SlotClaim('demo', 7, 2, $again)));
    }

    // No release is queued, because giving the slot of an ineligible task back is #4689; the slot stays held like the slot of a build that ended.
    public function testAClaimOfATaskTheWorkSourceNoLongerListsIsNotHeldAndQueuesNoRelease(): void
    {
        $this->fill(2, [7]);

        self::assertSame(ClaimStanding::NoLongerEligible, $this->heldClaims(false)->standingOf(new SlotClaim('demo', 7, 2, $this->builds->messages[0]->claimedAt)));
        self::assertSame([], $this->builds->releases);
    }

    // Forced order: the slot is released while the work source reads the task, so the slot read before that read alone would still answer Held.
    public function testAClaimReleasedDuringTheEligibilityReadIsNotHeld(): void
    {
        $this->fill(2, [7]);
        $source = self::createStub(WorkSource::class);
        $source->method('stillLists')->willReturnCallback(function (): DateTimeImmutable {
            self::assertTrue($this->slots()->release(2, 'demo', 7));

            return $this->vouched();
        });

        self::assertSame(ClaimStanding::Released, new SlotHeldClaims($this->slots(), $source)->standingOf(new SlotClaim('demo', 7, 2, $this->builds->messages[0]->claimedAt)));
    }

    public function testAClaimCheckedAgainstAShortListingIsUnreadAndKeepsItsSlot(): void
    {
        $this->fill(2, [7]);

        self::assertSame(ClaimStanding::Unread, $this->heldClaims(null)->standingOf(new SlotClaim('demo', 7, 2, $this->builds->messages[0]->claimedAt)));
        self::assertSame([], $this->builds->releases);
    }

    // No build, because building a claimed rework is #4688; its slot stays held as before the lane queued builds.
    public function testATakenReworkQueuesNoBuildYet(): void
    {
        $this->fillFrom(1, $this->source([new Task(7, 'First issue', 42, 'feat/7-first-issue')]));

        self::assertSame([], $this->builds->messages);
        self::assertEquals([7], $this->heldBySlots());
    }

    // Forced order, because only a send that fails after the commit and a release delivered before the next fill show that the slot is given back and the parked task is not claimed again.
    public function testABuildWhoseSendFailsAfterTheClaimGivesItsSlotBackAndTheNextFillQueuesOneBuildOfTheNextTask(): void
    {
        $this->builds->failingSends = 1;

        try {
            $this->fill(1, [7, 8]);
            self::fail('The failed send did not reach Messenger.');
        } catch (TransportException) {
        }

        $release = new ReleaseBuildSlot('demo', 1, 7, FillBuildSlotHandler::NOT_QUEUED);
        self::assertEquals([$release], $this->builds->releases);
        new ReleaseBuildSlotHandler($this->slots(), $this->tasks(), $this->manager(), self::getContainer()->get('state_machine.lane_task'), $this->builds, ['demo' => 100])($release);

        self::assertSame([], $this->heldBySlots());
        self::assertSame(['parked'], $this->placesOf(7));
        self::assertSame(FillBuildSlotHandler::NOT_QUEUED, $this->manager()->getRepository(LaneTask::class)->findOneBy(['task' => 7])?->whyItWaits());

        $this->fill(1, [7, 8]);

        self::assertEquals([8], $this->heldBySlots());
        self::assertSame([['demo', 8, 1]], $this->builds->claims());
    }

    // Forced order: slot 1 holds task 7 and a stale reader still offers only 7 to slot 2, so every claim of slot 2 is lost.
    public function testALostClaimQueuesNoBuild(): void
    {
        $this->fill(1, [7]);
        $offeredEvenIfHeld = self::createStub(WorkSource::class);
        $offeredEvenIfHeld->method('nextWork')->willReturn(WorkPick::picked(new Task(7, 'Task', null, null)));

        $this->fillFrom(2, $offeredEvenIfHeld);

        self::assertEquals([7], $this->heldBySlots());
        self::assertSame([['demo', 7, 1]], $this->builds->claims());
    }

    public function testAClaimLostOnABranchAnotherSlotHoldsQueuesOnlyTheBuildOfTheTaskTakenInstead(): void
    {
        $tasks = [new Task(7, 'First issue', 42, 'feat/7-first-issue'), new Task(8, 'Second issue', 42, 'feat/7-first-issue'), new Task(9, 'Independent issue', null, null)];

        $this->fillFrom(1, $this->source($tasks));
        $this->fillFrom(2, $this->source($tasks));

        self::assertEquals([7, 9], $this->heldBySlots());
        self::assertSame([['demo', 9, 2]], $this->builds->claims());
    }

    // Task 7 has no pull request yet, so its build pushes intakt/issue-7; task 8 reworks a pull request whose head is that same git branch, so the two claims collide on one branch and slot 2 takes task 9 instead.
    public function testAFreshBuildAndAReworkOfItsBranchCannotHoldTwoSlots(): void
    {
        $tasks = [new Task(7, 'First issue', null, null), new Task(8, 'Second issue', 42, BuildClaimedTask::freshBranchOf(7)), new Task(9, 'Independent issue', null, null)];

        $this->fillFrom(1, $this->source($tasks));
        $this->fillFrom(2, $this->source($tasks));

        self::assertSame([['demo', 7, 1], ['demo', 9, 2]], $this->builds->claims());
    }

    // Forced order as in the outranked claim above: slot 1's claim of alpha's task 7 is outranked by slot 2's start, so only slot 2's start of 7 and slot 1's start of beta's 8 queue a build.
    public function testAnOutrankedClaimQueuesNoBuild(): void
    {
        $shares = ['alpha' => 50, 'beta' => 50];
        $slotTwoFirst = function () use ($shares): void {
            $this->fillAmong(2, $this->sourceByProject(['alpha' => $this->tasksNumbered(7), 'beta' => $this->tasksNumbered(8)]), $shares);
        };

        $this->fillAmong(1, $this->sourceByProject(['alpha' => $this->tasksNumbered(7, 9), 'beta' => $this->tasksNumbered(8)], $slotTwoFirst), $shares);

        self::assertSame([['alpha', 7, 2], ['beta', 8, 1]], $this->builds->claims());
    }

    public function testAFillOutrankedInEveryWalkQueuesNoBuild(): void
    {
        $byProject = ['alpha' => $this->tasksNumbered(7), 'beta' => $this->tasksNumbered(8)];
        $askedFirst = '';
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(function (string $project) use ($byProject, &$askedFirst): WorkPick {
            if ('' === $askedFirst) {
                $askedFirst = $project;

                return WorkPick::picked($byProject[$project][0]);
            }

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

        self::assertInstanceOf(SlotStillOutranked::class, $thrown);
        self::assertSame([], $this->builds->messages);
    }

    public function testAFillOfASlotAnotherWorkerTookQueuesNoSecondBuild(): void
    {
        $this->fill(1, [7]);

        $this->fill(1, [3]);

        self::assertSame([['demo', 7, 1]], $this->builds->claims());
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($this->manager())->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());
        $this->builds = new QueuedBuilds($this->connection());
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

        return $source;
    }

    private function heldClaims(?bool $listed): SlotHeldClaims
    {
        $source = self::createStub(WorkSource::class);
        $source->method('stillLists')->willReturn(true === $listed ? $this->vouched() : $listed);

        return new SlotHeldClaims($this->slots(), $source);
    }

    private function vouched(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-11-10T10:00:00Z');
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
            $this->reviewCap(),
            HeadsInFlightChecks::off($source, $shares),
            $this->builds,
            new RolledBackClaim(self::getContainer()->get(ManagerRegistry::class)),
            NoHolds::forBuilds(),
        );
    }

    private function reviewCap(): ReviewCapAdmission
    {
        return new ReviewCapAdmission(new ReviewLaneHeads($this->manager()), 2, new NullLogger());
    }
}
