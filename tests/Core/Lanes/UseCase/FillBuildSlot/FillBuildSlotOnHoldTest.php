<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Domain\OwnerHoldRecord;
use Intakt\Core\Budget\Domain\SharedHoldRecord;
use Intakt\Core\Budget\Infrastructure\DoctrineHolds;
use Intakt\Core\Budget\Infrastructure\OwnerHolds;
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
use Intakt\Core\Lanes\UseCase\FillBuildSlot\BuildHolds;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\BuildsHeld;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\Claim;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlot;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlotHandler;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\ReviewCapAdmission;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\RolledBackClaim;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\Walk;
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
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;

#[Group('persistence')]
#[CoversClass(BuildHolds::class)]
#[CoversClass(BuildsHeld::class)]
#[CoversClass(FillBuildSlotHandler::class)]
#[CoversClass(Claim::class)]
#[UsesClass(DoctrineHolds::class)]
#[UsesClass(SharedHold::class)]
#[UsesClass(SharedHoldRecord::class)]
#[UsesClass(OwnerHoldRecord::class)]
#[UsesClass(OwnerHolds::class)]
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
#[UsesClass(ReviewCapAdmission::class)]
#[UsesClass(ReviewLaneHeads::class)]
final class FillBuildSlotOnHoldTest extends KernelTestCase
{
    private const string WEDNESDAY = '2026-12-02 10:00:00 UTC';

    private const string STAYS_FREE = 'A build slot stays free while a hold stops new builds.';

    private BufferingLogger $log;

    private MockClock $clock;

    #[TestWith([SharedHold::Pause])]
    #[TestWith([SharedHold::Drain])]
    public function testAHeldInstallLeavesAFreeSlotFreeWithoutAskingForWork(SharedHold $hold): void
    {
        $this->place($hold, '+1 hour');
        $source = $this->createMock(WorkSource::class);
        $source->expects(self::never())->method('nextWork');

        $this->fill(1, $source);

        self::assertSame([[], 0], [$this->heldBySlots(), $this->buildStarts()]);
        self::assertSame([['info', self::STAYS_FREE, ['slot' => 1, 'hold' => $hold->value]]], $this->log->cleanLogs());
    }

    public function testADrainLeavesTheFreeSlotFreeAndTheSlotAssignedBeforeItKeepsItsTask(): void
    {
        $this->fill(1, $this->offering(7, 8));
        $this->place(SharedHold::Drain, '+1 hour');

        $this->fill(1, $this->offering(7, 8));
        $this->fill(2, $this->offering(7, 8));

        self::assertSame([[7], 1, ['building', 'unseen']], [$this->heldBySlots(), $this->buildStarts(), $this->placesOf(7, 8)]);
        self::assertSame([['info', self::STAYS_FREE, ['slot' => 2, 'hold' => 'drain']]], $this->log->cleanLogs());
    }

    /**
     * @param list<SharedHold> $placed
     */
    #[TestWith([[SharedHold::Pause, SharedHold::Drain]], 'pause placed first')]
    #[TestWith([[SharedHold::Drain, SharedHold::Pause]], 'drain placed first')]
    public function testAPauseWinsOverADrainWhicheverWasPlacedFirst(array $placed): void
    {
        foreach ($placed as $hold) {
            $this->place($hold, '+1 hour');
        }

        $this->fill(1, $this->offering(7));

        self::assertSame([[], [['info', self::STAYS_FREE, ['slot' => 1, 'hold' => 'pause']]]], [$this->heldBySlots(), $this->log->cleanLogs()]);
    }

    #[TestWith([SharedHold::Pause])]
    #[TestWith([SharedHold::Drain])]
    public function testAFreeSlotTakesItsTaskOnceTheHoldHasEnded(SharedHold $hold): void
    {
        $this->place($hold, '+1 hour');
        $this->clock->modify('+1 hour');

        $this->fill(1, $this->offering(7));

        self::assertSame([[7], 1, []], [$this->heldBySlots(), $this->buildStarts(), $this->log->cleanLogs()]);
    }

    public function testAnOwnerPauseLeavesAFreeSlotFreeUntilTheOwnerLiftsIt(): void
    {
        $owner = new OwnerHolds($this->connection(), $this->clock);
        $owner->place(SharedHold::Pause, $this->clock->now()->modify('+1 day'));
        $source = $this->createMock(WorkSource::class);
        $source->expects(self::never())->method('nextWork');
        $this->fill(1, $source);
        self::assertSame([[], 0], [$this->heldBySlots(), $this->buildStarts()]);

        self::assertTrue($owner->lift(SharedHold::Pause));
        $this->fill(1, $this->offering(7));

        self::assertSame([[7], 1], [$this->heldBySlots(), $this->buildStarts()]);
        self::assertSame([['info', self::STAYS_FREE, ['slot' => 1, 'hold' => 'pause']]], $this->log->cleanLogs());
    }

    public function testAnOwnerDrainLeavesFreeSlotsFreeWhileTheRunningBuildKeepsItsSlotUntilItEnds(): void
    {
        $this->fill(1, $this->offering(7, 8));
        new OwnerHolds($this->connection(), $this->clock)->place(SharedHold::Drain, $this->clock->now()->modify('+1 day'));

        $this->fill(2, $this->offering(7, 8));
        self::assertSame([[7], 1, ['building', 'unseen']], [$this->heldBySlots(), $this->buildStarts(), $this->placesOf(7, 8)]);

        self::assertTrue(new BuildSlots($this->connection())->release(1, 'demo', 7));
        $this->fill(1, $this->offering(8));

        self::assertSame([[], 1], [$this->heldBySlots(), $this->buildStarts()]);
        self::assertSame([['info', self::STAYS_FREE, ['slot' => 2, 'hold' => 'drain']], ['info', self::STAYS_FREE, ['slot' => 1, 'hold' => 'drain']]], $this->log->cleanLogs());
    }

    public function testAFreeSlotTakesItsTaskOnceTheOwnerLiftsTheDrain(): void
    {
        $owner = new OwnerHolds($this->connection(), $this->clock);
        $owner->place(SharedHold::Drain, $this->clock->now()->modify('+1 day'));
        $this->fill(1, $this->offering(7));
        self::assertSame([[], 0], [$this->heldBySlots(), $this->buildStarts()]);

        self::assertTrue($owner->lift(SharedHold::Drain));
        $this->fill(1, $this->offering(7));

        self::assertSame([[7], 1], [$this->heldBySlots(), $this->buildStarts()]);
        self::assertSame([['info', self::STAYS_FREE, ['slot' => 1, 'hold' => 'drain']]], $this->log->cleanLogs());
    }

    public function testLiftingTheOwnerDrainLeavesTheOwnerPauseHoldingTheFreeSlot(): void
    {
        $owner = new OwnerHolds($this->connection(), $this->clock);
        $owner->place(SharedHold::Pause, $this->clock->now()->modify('+1 day'));
        $owner->place(SharedHold::Drain, $this->clock->now()->modify('+1 day'));

        self::assertTrue($owner->lift(SharedHold::Drain));
        $this->fill(1, $this->offering(7));

        self::assertSame([[], 0], [$this->heldBySlots(), $this->buildStarts()]);
        self::assertSame([['info', self::STAYS_FREE, ['slot' => 1, 'hold' => 'pause']]], $this->log->cleanLogs());
    }

    public function testLiftingTheOwnerPauseLeavesTheOwnerDrainHoldingTheFreeSlot(): void
    {
        $owner = new OwnerHolds($this->connection(), $this->clock);
        $owner->place(SharedHold::Pause, $this->clock->now()->modify('+1 day'));
        $owner->place(SharedHold::Drain, $this->clock->now()->modify('+1 day'));

        self::assertTrue($owner->lift(SharedHold::Pause));
        $this->fill(1, $this->offering(7));

        self::assertSame([[], 0], [$this->heldBySlots(), $this->buildStarts()]);
        self::assertSame([['info', self::STAYS_FREE, ['slot' => 1, 'hold' => 'drain']]], $this->log->cleanLogs());
    }

    public function testAnOwnerPauseLapsesAtItsEnd(): void
    {
        new OwnerHolds($this->connection(), $this->clock)->place(SharedHold::Pause, $this->clock->now()->modify('+1 hour'));
        $this->clock->modify('+1 hour');

        $this->fill(1, $this->offering(7));

        self::assertSame([[7], 1, []], [$this->heldBySlots(), $this->buildStarts(), $this->log->cleanLogs()]);
    }

    #[TestWith([SharedHold::Pause])]
    #[TestWith([SharedHold::Drain])]
    public function testAHoldPlacedDuringTheFirstLookupStopsTheNextLookup(SharedHold $hold): void
    {
        $lookups = 0;
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(function () use ($hold, &$lookups): WorkPick {
            ++$lookups;
            $this->place($hold, '+1 hour');

            return WorkPick::picked(new Task(7, 'Task 7', null, null));
        });

        $this->fill(1, $source, ['demo' => 50, 'other' => 50]);

        self::assertSame([1, [], 0], [$lookups, $this->heldBySlots(), $this->buildStarts()]);
        self::assertSame([['info', self::STAYS_FREE, ['slot' => 1, 'hold' => $hold->value]]], $this->log->cleanLogs());
    }

    #[TestWith([SharedHold::Pause])]
    #[TestWith([SharedHold::Drain])]
    public function testAHoldPlacedBeforeTheLookupAfterALostClaimStopsThatLookup(SharedHold $hold): void
    {
        $sameBranch = self::createStub(WorkSource::class);
        $sameBranch->method('nextWork')->willReturn(WorkPick::picked(new Task(7, 'Task 7', 3, 'fix/shared')));
        $this->fill(1, $sameBranch);
        $lookups = 0;
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(function () use ($hold, &$lookups): WorkPick {
            ++$lookups;
            $this->place($hold, '+1 hour');

            return WorkPick::picked(new Task(9, 'Task 9', 4, 'fix/shared'));
        });

        $this->fill(2, $source);

        self::assertSame([1, [7], 1], [$lookups, $this->heldBySlots(), $this->buildStarts()]);
        self::assertSame([['info', self::STAYS_FREE, ['slot' => 2, 'hold' => $hold->value]]], $this->log->cleanLogs());
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($this->manager())->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());
        $this->log = new BufferingLogger();
        $this->clock = new MockClock(self::WEDNESDAY);
    }

    private function place(SharedHold $hold, string $for): void
    {
        new DoctrineHolds($this->manager(), $this->clock)->hold($hold, $this->clock->now()->modify($for));
    }

    private function offering(int ...$numbers): WorkSource
    {
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(static function (string $project, WorkerState $worker, PassedOverTasks $passedOver) use ($numbers): WorkPick {
            $next = array_find($numbers, static fn (int $number): bool => !$passedOver->contains($number));

            return null === $next ? WorkPick::nothing(NothingPicked::NoTaskReady) : WorkPick::picked(new Task($next, 'Task '.$next, null, null));
        });

        return $source;
    }

    /**
     * @param array<string, int> $shares
     */
    private function fill(int $slot, WorkSource $source, array $shares = ['demo' => 100]): void
    {
        new FillBuildSlotHandler(
            $source,
            new BuildSlots($this->connection()),
            new LaneTasks($this->manager()),
            new BuildStarts($this->manager()),
            $this->manager(),
            self::getContainer()->get('state_machine.lane_task'),
            2,
            $shares,
            $this->clock,
            new ReviewCapAdmission(new ReviewLaneHeads($this->manager()), 2, new NullLogger()),
            HeadsInFlightChecks::off($source, $shares),
            new QueuedBuilds($this->connection()),
            new RolledBackClaim(self::getContainer()->get(ManagerRegistry::class)),
            new BuildHolds(new DoctrineHolds($this->manager(), $this->clock), $this->log),
        )(new FillBuildSlot('demo', $slot));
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
        $count = $this->connection()->fetchOne('SELECT COUNT(*) FROM build_start');
        self::assertIsInt($count);

        return $count;
    }

    /**
     * @return list<string>
     */
    private function placesOf(int ...$numbers): array
    {
        return array_values(array_map($this->placeOf(...), $numbers));
    }

    private function placeOf(int $number): string
    {
        $state = $this->connection()->fetchOne('SELECT state FROM lane_task WHERE task = ?', [$number]);

        return is_string($state) ? $state : 'unseen';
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
