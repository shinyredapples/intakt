<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\ORM\EntityManager;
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
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Domain\ShareStanding;
use Intakt\Core\Lanes\Domain\WeeklyStarts;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\BuildStarts;
use Intakt\Core\Lanes\Infrastructure\LaneTaskMarkingStore;
use Intakt\Core\Lanes\Infrastructure\LaneTasks;
use Intakt\Core\Lanes\Infrastructure\LaneTaskStateMachine;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\BuildHolds;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlot;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlotHandler;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\ReviewCapAdmission;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\RolledBackClaim;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\Walk;
use Intakt\Plugin\WorkSource\Contract\NothingPicked;
use Intakt\Plugin\WorkSource\Contract\PassedOverTasks;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\TaskPriority;
use Intakt\Plugin\WorkSource\Contract\WorkPick;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Intakt\Tests\Support\KernelTestCase;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Workflow\WorkflowInterface;

// Two connections to one SQLite file, because a slot's read and another slot's commit only collide across connections: one connection can never refuse itself.
#[Group('persistence')]
#[CoversClass(FillBuildSlotHandler::class)]
#[CoversClass(BuildSlots::class)]
#[CoversClass(LaneTasks::class)]
#[UsesClass(PassedOverTasks::class)]
#[UsesClass(BuildSlot::class)]
#[UsesClass(Branch::class)]
#[UsesClass(FillBuildSlot::class)]
#[UsesClass(LaneTask::class)]
#[UsesClass(LaneTaskState::class)]
#[UsesClass(LaneTaskTransition::class)]
#[UsesClass(LaneTaskStateMachine::class)]
#[UsesClass(LaneTaskMarkingStore::class)]
#[UsesClass(ReviewCapAdmission::class)]
#[UsesClass(ReviewLaneHeads::class)]
#[UsesClass(ReviewLaneHead::class)]
#[UsesClass(Walk::class)]
#[UsesClass(ProjectsWithAShare::class)]
#[UsesClass(ShareStanding::class)]
#[UsesClass(WeeklyStarts::class)]
#[UsesClass(BuildStarts::class)]
#[UsesClass(Task::class)]
#[UsesClass(BuildHolds::class)]
#[UsesClass(DoctrineHolds::class)]
#[UsesClass(SharedHold::class)]
#[UsesClass(SharedHoldRecord::class)]
#[UsesClass(OwnerHoldRecord::class)]
#[UsesClass(OwnerHolds::class)]
final class FillBuildSlotOnTwoConnectionsTest extends KernelTestCase
{
    private const string WEDNESDAY = '2026-12-02 10:00:00 UTC';

    private string $file;

    private Connection $first;

    private Connection $second;

    // Forced order: slot 2's whole fill starts after slot 1 read its task under the lock and before slot 1 commits. Slot 1 holds SQLite's write lock by then, so slot 2 is refused (at once here, after the busy timeout on an install) and fills when it is delivered again; slot 1 never throws.
    /**
     * @param list<int> $held
     */
    #[TestWith(['WAL', null, [7, 8]], 'write-ahead log, another branch')]
    #[TestWith(['DELETE', null, [7, 8]], 'rollback journal, another branch')]
    #[TestWith(['WAL', 'feat/7-shared', [7]], 'write-ahead log, the same branch')]
    public function testASlotThatReadItsTaskKeepsItWhenAnotherSlotFillsBeforeItCommits(string $journal, ?string $head, array $held): void
    {
        $this->open('pdo_sqlite', $journal);
        $reworkOf = null === $head ? null : 42;
        $slotTwo = $this->handlerOn($this->second, $this->alwaysPicking(new Task(8, 'Other', $reworkOf, $head)));
        $refused = false;
        $slotTwoFills = static function () use ($slotTwo, &$refused): void {
            try {
                $slotTwo(new FillBuildSlot('demo', 2));
            } catch (RetryableException) {
                $refused = true;
            }
        };
        $slotOne = $this->handlerOn($this->first, $this->alwaysPicking(new Task(7, 'Task', $reworkOf, $head)), beforeTheStartIsChecked: $slotTwoFills);

        $slotOne(new FillBuildSlot('demo', 1));

        self::assertTrue($refused);
        self::assertEquals([7], $this->heldBySlots());

        $slotTwo(new FillBuildSlot('demo', 2));

        self::assertEquals($held, $this->heldBySlots());
    }

    // Forced order: slot 2 takes task 8 of pull request 42 and commits between slot 1's pick of task 7 (the same pull request) and slot 1's claim, so slot 1 loses that claim to the branch index and takes task 9.
    public function testASlotWhoseBranchAnotherConnectionTookAfterItsPickTakesTheNextTask(): void
    {
        $this->open('pdo_sqlite', 'WAL');
        $slotTwo = $this->handlerOn($this->second, $this->alwaysPicking(new Task(8, 'Same branch', 42, 'feat/7-shared')));
        $picks = 0;
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(static function (string $project, mixed $worker, PassedOverTasks $passedOver) use ($slotTwo, &$picks): WorkPick {
            if (1 === ++$picks) {
                $slotTwo(new FillBuildSlot('demo', 2));
            }

            return WorkPick::picked($passedOver->contains(7) ? new Task(9, 'Another branch', null, null) : new Task(7, 'Same branch', 42, 'feat/7-shared'));
        });

        $this->handlerOn($this->first, $source)(new FillBuildSlot('demo', 1));

        self::assertEquals([9, 8], $this->heldBySlots());
    }

    // Forced order: another writer holds SQLite's write lock at slot 1's first claim and has let go at its second pick, because a lock wait says nothing about who holds the task and must not pass it over.
    #[TestWith(['WAL'], 'write-ahead log')]
    #[TestWith(['DELETE'], 'rollback journal')]
    public function testASlotRefusedByAnotherWriterAsksForTheSamePickAgainAndTakesIt(string $journal): void
    {
        $this->open('pdo_sqlite', $journal);
        $picks = 0;
        $source = $this->pickingSeven(function () use (&$picks): void {
            if (1 === ++$picks) {
                $this->holdTheWriteLock();

                return;
            }

            $this->letTheSecondConnectionGo();
        });

        $this->handlerOn($this->first, $source)(new FillBuildSlot('demo', 1));

        self::assertSame(2, $picks);
        self::assertEquals([7], $this->heldBySlots());
    }

    public function testASlotStillRefusedAtItsThirdClaimThrowsTheRefusalAndHoldsNothing(): void
    {
        $this->open('pdo_sqlite', 'WAL');
        $picks = 0;
        $source = $this->pickingSeven(function () use (&$picks): void {
            if (1 === ++$picks) {
                $this->holdTheWriteLock();
            }
        });
        $thrown = null;

        try {
            $this->handlerOn($this->first, $source)(new FillBuildSlot('demo', 1));
        } catch (RetryableException $refusal) {
            $thrown = $refusal;
        }
        $this->second->rollBack();

        self::assertInstanceOf(RetryableException::class, $thrown);
        self::assertSame(3, $picks);
        self::assertFalse($this->first->isTransactionActive());
        self::assertSame([], $this->heldBySlots());
    }

    // Forced order: on the rollback journal a reader lets slot 1 write and refuses only its COMMIT, which SQLite then keeps open. The reader is gone at the second pick, and the slot must start a new transaction for it.
    /**
     * @param 'pdo_sqlite'|'sqlite3' $driver
     */
    #[TestWith(['pdo_sqlite', '01a2ad00-0000-7000-8000-000000000001'], 'PDO driver')]
    #[TestWith(['sqlite3', '01a2ad11-1111-7111-8111-111111111111'], 'native driver')]
    #[RequiresPhpExtension('sqlite3')]
    public function testASlotWhoseCommitAReaderRefusedRollsBackAndTakesItsTaskAtTheNextPick(string $driver, string $id): void
    {
        $this->open($driver, 'DELETE');
        $this->recordTaskSevenAs($id);
        $picks = 0;
        $source = $this->pickingSeven(function () use (&$picks): void {
            ++$picks;
            $this->letTheSecondConnectionGo();
        });
        $readAtTheFirstPick = function () use (&$picks): void {
            if (1 === $picks) {
                $this->holdAReadOpen();
            }
        };

        $this->handlerOn($this->first, $source, beforeTheStartIsChecked: $readAtTheFirstPick)(new FillBuildSlot('demo', 1));

        self::assertSame(2, $picks);
        self::assertEquals([7], $this->heldBySlots());
        self::assertSame('building', $this->first->fetchOne('SELECT state FROM lane_task WHERE task = 7'));
    }

    // Forced order: the engine ends slot 1's transaction under its claim, as InnoDB does to a deadlock victim, and refuses the statement after it, so the rollback DBAL is still asked for finds no transaction. The refusal, not that rollback's failure, must reach the handler, which then fills again.
    public function testASlotWhoseTransactionTheEngineEndedKeepsTheRefusalAndTakesItsTaskAtTheNextPick(): void
    {
        $this->open('pdo_sqlite', 'WAL');
        $picks = 0;
        $source = $this->pickingSeven(function () use (&$picks): void {
            ++$picks;
            $this->letTheSecondConnectionGo();
        });
        $endedByTheEngine = function () use (&$picks): void {
            if (1 !== $picks) {
                return;
            }

            $native = $this->first->getNativeConnection();
            self::assertInstanceOf(PDO::class, $native);
            $native->rollBack();
            $this->holdTheWriteLock();
            $this->first->executeStatement('INSERT INTO build_slot (number) VALUES (5)');
        };

        $this->handlerOn($this->first, $source, beforeTheStartIsChecked: $endedByTheEngine)(new FillBuildSlot('demo', 1));

        self::assertSame(2, $picks);
        self::assertEquals([7], $this->heldBySlots());
        self::assertFalse($this->first->isTransactionActive());
    }

    // Forced order: alpha stands two starts ahead of beta and offers urgent task 7. Slot 2 takes 7 ahead of the share order and commits after slot 1 asked beta and before slot 1 asked alpha, so slot 1 loses 7, alpha's next task 9 is normal work, and slot 1 takes beta's task in the share order.
    public function testTwoSlotsOnTwoProjectsGiveTheUrgentTaskTheFirstSlotAndTheShareOrderTheSecond(): void
    {
        $this->open('pdo_sqlite', 'WAL');
        $this->recordStartsOn($this->first, 'alpha', 'alpha');
        $byProject = ['alpha' => [$this->urgent(7), new Task(9, 'Task 9', null, null)], 'beta' => [new Task(8, 'Task 8', null, null), new Task(10, 'Task 10', null, null)]];
        $slotTwo = $this->handlerAmongTwoProjectsOn($this->second, $this->sourceByProject($byProject));
        $slotTwoFills = static function () use ($slotTwo): void {
            $slotTwo(new FillBuildSlot('alpha', 2));
        };

        $this->handlerAmongTwoProjectsOn($this->first, $this->sourceByProject($byProject, $slotTwoFills))(new FillBuildSlot('alpha', 1));

        self::assertEquals([8, 7], $this->heldBySlots());
        self::assertSame([3, 1], $this->startsOn($this->first, 'alpha', 'beta'));
    }

    // Forced order: both projects offer urgent work and stand level. Slot 2 takes alpha's urgent task 7 and commits its start after slot 1 asked alpha and before slot 1 claims, so slot 1's claim of alpha's next urgent task 9 is outranked among the urgent projects and slot 1 takes beta's urgent task 8.
    public function testAnUrgentClaimOutrankedByAnotherConnectionsUrgentStartTakesTheOtherUrgentProject(): void
    {
        $this->open('pdo_sqlite', 'WAL');
        $byProject = ['alpha' => [$this->urgent(7), $this->urgent(9)], 'beta' => [$this->urgent(8)]];
        $slotTwo = $this->handlerAmongTwoProjectsOn($this->second, $this->sourceByProject($byProject));
        $slotTwoFills = static function () use ($slotTwo): void {
            $slotTwo(new FillBuildSlot('alpha', 2));
        };

        $this->handlerAmongTwoProjectsOn($this->first, $this->sourceByProject($byProject, $slotTwoFills))(new FillBuildSlot('alpha', 1));

        self::assertEquals([8, 7], $this->heldBySlots());
        self::assertSame('waiting', $this->first->fetchOne('SELECT state FROM lane_task WHERE task = 9'));
        self::assertSame([1, 1], $this->startsOn($this->first, 'alpha', 'beta'));
    }

    // Forced order: the other connection commits the hold after slot 1 picked urgent task 7 and before slot 1 claims it, so the claim reads the hold under the write lock and rolls back, also past the review cap's urgent exception.
    #[TestWith([SharedHold::Pause])]
    #[TestWith([SharedHold::Drain])]
    public function testAHoldCommittedAfterThePickOfAnUrgentTaskLeavesNoClaimAndNoStart(SharedHold $hold): void
    {
        $this->open('pdo_sqlite', 'WAL');
        $placed = false;
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(function () use ($hold, &$placed): WorkPick {
            if (!$placed) {
                $placed = true;
                $this->placeOn($this->second, $hold);
            }

            return WorkPick::picked($this->urgent(7));
        });

        $this->handlerOn($this->first, $source)(new FillBuildSlot('demo', 1));

        self::assertSame([[], 0, 'waiting'], [$this->heldBySlots(), $this->buildStartsOn($this->first), $this->first->fetchOne('SELECT state FROM lane_task WHERE task = 7')]);
    }

    // Forced order: the other connection commits the owner's pause (intakt:pause) or drain (intakt:drain) after slot 1 picked urgent task 7 and before slot 1 claims it, so the claim reads it under the write lock and rolls back.
    #[TestWith([SharedHold::Pause])]
    #[TestWith([SharedHold::Drain])]
    public function testAnOwnerHoldCommittedAfterThePickOfAnUrgentTaskLeavesNoClaimAndNoStart(SharedHold $hold): void
    {
        $this->open('pdo_sqlite', 'WAL');
        $placed = false;
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(function () use ($hold, &$placed): WorkPick {
            if (!$placed) {
                $placed = true;
                $clock = new MockClock();
                new OwnerHolds($this->second, $clock)->place($hold, $clock->now()->modify('+1 day'));
            }

            return WorkPick::picked($this->urgent(7));
        });

        $this->handlerOn($this->first, $source)(new FillBuildSlot('demo', 1));

        self::assertSame([[], 0, 'waiting'], [$this->heldBySlots(), $this->buildStartsOn($this->first), $this->first->fetchOne('SELECT state FROM lane_task WHERE task = 7')]);
    }

    // Forced order: the other connection places a pause while slot 1's claim holds SQLite's write lock, so the pause waits (refused at once here) and lands after the commit, and the slot keeps the task it claimed until its build ends.
    public function testAPausePlacedWhileAClaimHoldsTheWriteLockLeavesTheClaimedSlotOccupied(): void
    {
        $this->open('pdo_sqlite', 'WAL');
        $refused = false;
        $pauses = function () use (&$refused): void {
            try {
                $this->placeOn($this->second, SharedHold::Pause);
            } catch (RetryableException) {
                $refused = true;
            }
        };

        $this->handlerOn($this->first, $this->alwaysPicking(new Task(7, 'Task', null, null)), beforeTheStartIsChecked: $pauses)(new FillBuildSlot('demo', 1));
        $this->placeOn($this->second, SharedHold::Pause);
        $this->handlerOn($this->first, $this->alwaysPicking(new Task(8, 'Other', null, null)))(new FillBuildSlot('demo', 2));

        self::assertSame([true, [7], 1], [$refused, $this->heldBySlots(), $this->buildStartsOn($this->first)]);
    }

    protected function tearDown(): void
    {
        $this->second->close();
        $this->first->close();
        array_map(unlink(...), array_filter([$this->file, $this->file.'-wal', $this->file.'-shm'], is_file(...)));

        parent::tearDown();
    }

    // No busy timeout, so a refusal that an install waits out is reported at once: one process cannot wait for itself.
    /**
     * @param 'pdo_sqlite'|'sqlite3' $driver
     */
    private function open(string $driver, string $journal): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'lane');
        $this->first = DriverManager::getConnection(['driver' => $driver, 'path' => $this->file]);
        $this->second = DriverManager::getConnection(['driver' => $driver, 'path' => $this->file]);
        $this->first->fetchOne('PRAGMA journal_mode='.$journal);
        $this->first->executeStatement('PRAGMA busy_timeout=0');
        $this->second->executeStatement('PRAGMA busy_timeout=0');
        $manager = $this->managerOn($this->first);
        new SchemaTool($manager)->createSchema([$manager->getClassMetadata(LaneTask::class), $manager->getClassMetadata(BuildSlot::class), $manager->getClassMetadata(BuildStart::class), $manager->getClassMetadata(ReviewLaneHead::class), $manager->getClassMetadata(SharedHoldRecord::class), $manager->getClassMetadata(OwnerHoldRecord::class)]);
    }

    private function alwaysPicking(Task $task): WorkSource
    {
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturn(WorkPick::picked($task));

        return $source;
    }

    private function handlerOn(Connection $connection, WorkSource $source, ?Closure $beforeTheStartIsChecked = null): FillBuildSlotHandler
    {
        $manager = $this->managerOn($connection);
        $workflow = self::getContainer()->get('state_machine.lane_task');
        self::assertInstanceOf(WorkflowInterface::class, $workflow);
        $interleaved = self::createStub(WorkflowInterface::class);
        $interleaved->method('can')->willReturnCallback(static function (object $task, string $transition) use ($workflow, $beforeTheStartIsChecked): bool {
            if ($beforeTheStartIsChecked instanceof Closure) {
                $beforeTheStartIsChecked();
            }

            return $workflow->can($task, $transition);
        });
        $interleaved->method('apply')->willReturnCallback($workflow->apply(...));

        return new FillBuildSlotHandler($source, new BuildSlots($connection), new LaneTasks($manager), new BuildStarts($manager), $manager, $interleaved, 2, ['demo' => 100], new MockClock(), new ReviewCapAdmission(new ReviewLaneHeads($manager), 2, new NullLogger()), HeadsInFlightChecks::off($source, ['demo' => 100]), new QueuedBuilds($connection), new RolledBackClaim(self::getContainer()->get(ManagerRegistry::class)), $this->holdsOn($manager));
    }

    /**
     * @return list<mixed>
     */
    private function heldBySlots(): array
    {
        return $this->first->fetchFirstColumn('SELECT l.task FROM build_slot b JOIN lane_task l ON l.id = b.task ORDER BY b.number');
    }

    private function holdTheWriteLock(): void
    {
        $this->second->beginTransaction();
        $this->second->executeStatement('INSERT INTO build_slot (number) VALUES (9)');
    }

    private function letTheSecondConnectionGo(): void
    {
        if ($this->second->isTransactionActive()) {
            $this->second->rollBack();
        }
    }

    private function pickingSeven(Closure $atEachPick): WorkSource
    {
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(static function () use ($atEachPick): WorkPick {
            $atEachPick();

            return WorkPick::picked(new Task(7, 'Task', null, null));
        });

        return $source;
    }

    // With a fixed id, because a uuid is stored as text and PHP before 8.6 cuts text at its first NUL byte on the native driver (php/php-src#20704), which a drawn id holds about once in 24: only the PDO driver's id has one.
    private function recordTaskSevenAs(string $id): void
    {
        $this->first->insert(
            'lane_task',
            ['id' => Uuid::fromString($id), 'project' => 'demo', 'task' => 7, 'state' => LaneTaskState::Waiting->value],
            ['id' => UuidType::NAME],
        );
    }

    private function holdAReadOpen(): void
    {
        $this->second->beginTransaction();
        $this->second->fetchOne('SELECT COUNT(*) FROM build_slot');
    }

    private function recordStartsOn(Connection $connection, string ...$projects): void
    {
        $starts = new BuildStarts($this->managerOn($connection));
        foreach ($projects as $project) {
            $starts->record($project, new MockClock(self::WEDNESDAY)->now());
        }
    }

    private function urgent(int $number): Task
    {
        return new Task($number, 'Task '.$number, null, null, TaskPriority::Urgent);
    }

    // The hook runs once, before the first answer of any project, because that is the gap another slot can fill in production.
    /**
     * @param array<string, list<Task>> $byProject
     */
    private function sourceByProject(array $byProject, ?Closure $beforeTheFirstAnswer = null): WorkSource
    {
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(static function (string $project, mixed $worker, PassedOverTasks $passedOver) use ($byProject, &$beforeTheFirstAnswer): WorkPick {
            if ($beforeTheFirstAnswer instanceof Closure) {
                $hook = $beforeTheFirstAnswer;
                $beforeTheFirstAnswer = null;
                $hook();
            }

            $next = array_find($byProject[$project] ?? [], static fn (Task $task): bool => !$passedOver->contains($task->number));

            return $next instanceof Task ? WorkPick::picked($next) : WorkPick::nothing(NothingPicked::NoTaskReady);
        });

        return $source;
    }

    private function handlerAmongTwoProjectsOn(Connection $connection, WorkSource $source): FillBuildSlotHandler
    {
        $manager = $this->managerOn($connection);
        $workflow = self::getContainer()->get('state_machine.lane_task');
        self::assertInstanceOf(WorkflowInterface::class, $workflow);

        return new FillBuildSlotHandler($source, new BuildSlots($connection), new LaneTasks($manager), new BuildStarts($manager), $manager, $workflow, 2, ['alpha' => 50, 'beta' => 50], new MockClock(self::WEDNESDAY), new ReviewCapAdmission(new ReviewLaneHeads($manager), 2, new NullLogger()), HeadsInFlightChecks::off($source, ['alpha' => 50, 'beta' => 50]), new QueuedBuilds($connection), new RolledBackClaim(self::getContainer()->get(ManagerRegistry::class)), $this->holdsOn($manager));
    }

    /**
     * @return list<int>
     */
    private function startsOn(Connection $connection, string ...$projects): array
    {
        $week = new BuildStarts($this->managerOn($connection))->thisWeek(new MockClock(self::WEDNESDAY)->now());

        return array_values(array_map($week->of(...), $projects));
    }

    private function placeOn(Connection $connection, SharedHold $hold): void
    {
        $clock = new MockClock();

        new DoctrineHolds($this->managerOn($connection), $clock)->hold($hold, $clock->now()->modify('+1 day'));
    }

    private function buildStartsOn(Connection $connection): int
    {
        $count = $connection->fetchOne('SELECT COUNT(*) FROM build_start');
        self::assertIsInt($count);

        return $count;
    }

    private function holdsOn(EntityManagerInterface $manager): BuildHolds
    {
        return new BuildHolds(new DoctrineHolds($manager, new MockClock()), new NullLogger(), NoHolds::ownerWithPlaces(), NoHolds::noNotices());
    }

    private function managerOn(Connection $connection): EntityManagerInterface
    {
        $shared = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $shared);

        return new EntityManager($connection, $shared->getConfiguration());
    }
}
