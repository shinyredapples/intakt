<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

use Closure;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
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
use Intakt\Core\Lanes\UseCase\FillBuildSlot\AdmissionOrderOutdated;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlot;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlotHandler;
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
use SensitiveParameter;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Workflow\WorkflowInterface;

// Two connections to one SQLite file, because a slot's read and another slot's commit only collide across connections: one connection can never refuse itself.
#[Group('persistence')]
#[CoversClass(FillBuildSlotHandler::class)]
#[CoversClass(BuildSlots::class)]
#[CoversClass(LaneTasks::class)]
#[CoversClass(BuildStarts::class)]
#[CoversClass(AdmissionOrderOutdated::class)]
#[UsesClass(BuildStart::class)]
#[UsesClass(ProjectAdmission::class)]
#[UsesClass(Candidate::class)]
#[UsesClass(BuildSlot::class)]
#[UsesClass(Branch::class)]
#[UsesClass(FillBuildSlot::class)]
#[UsesClass(LaneTask::class)]
#[UsesClass(LaneTaskState::class)]
#[UsesClass(LaneTaskTransition::class)]
#[UsesClass(LaneTaskStateMachine::class)]
#[UsesClass(LaneTaskMarkingStore::class)]
final class FillBuildSlotOnTwoConnectionsTest extends KernelTestCase
{
    private string $file;

    private Connection $first;

    private Connection $second;

    /** @var array<string, int> */
    private array $shares = ['demo' => 20];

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
        $slotTwo = $this->handlerOn($this->second, $this->alwaysPicking(new Task(8, 'Other', $reworkOf, $head, TaskPriority::Normal)));
        $refused = false;
        $slotTwoFills = static function () use ($slotTwo, &$refused): void {
            try {
                $slotTwo(new FillBuildSlot(2));
            } catch (RetryableException) {
                $refused = true;
            }
        };
        $slotOne = $this->handlerOn($this->first, $this->alwaysPicking(new Task(7, 'Task', $reworkOf, $head, TaskPriority::Normal)), beforeTheStartIsChecked: $slotTwoFills);

        $slotOne(new FillBuildSlot(1));

        self::assertTrue($refused);
        self::assertEquals([7], $this->heldBySlots());

        $slotTwo(new FillBuildSlot(2));

        self::assertEquals($held, $this->heldBySlots());
    }

    // Forced order: slot 2 takes task 8 of pull request 42 and commits between slot 1's pick of task 7 (the same pull request) and slot 1's claim, so slot 1 loses that claim to the branch index and takes task 9.
    public function testASlotWhoseBranchAnotherConnectionTookAfterItsPickTakesTheNextTask(): void
    {
        $this->open('pdo_sqlite', 'WAL');
        $slotTwo = $this->handlerOn($this->second, $this->alwaysPicking(new Task(8, 'Same branch', 42, 'feat/7-shared', TaskPriority::Normal)));
        $picks = 0;
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(static function (string $project, mixed $worker, array $passedOver) use ($slotTwo, &$picks): WorkPick {
            if (1 === ++$picks) {
                $slotTwo(new FillBuildSlot(2));
            }

            return WorkPick::picked([] === $passedOver ? new Task(7, 'Same branch', 42, 'feat/7-shared', TaskPriority::Normal) : new Task(9, 'Another branch', null, null, TaskPriority::Normal));
        });

        $this->handlerOn($this->first, $source)(new FillBuildSlot(1));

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

        $this->handlerOn($this->first, $source)(new FillBuildSlot(1));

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
            $this->handlerOn($this->first, $source)(new FillBuildSlot(1));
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

        $this->handlerOn($this->first, $source, beforeTheStartIsChecked: $readAtTheFirstPick)(new FillBuildSlot(1));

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

        $this->handlerOn($this->first, $source, beforeTheStartIsChecked: $endedByTheEngine)(new FillBuildSlot(1));

        self::assertSame(2, $picks);
        self::assertEquals([7], $this->heldBySlots());
        self::assertFalse($this->first->isTransactionActive());
    }

    // Forced order: slot 1 claims alpha's task and holds SQLite's write lock while slot 2 fills, so slot 2 is refused; delivered again after slot 1 committed, it counts alpha's start and takes beta's task.
    public function testTwoSlotsFilledInForcedOrderGiveEachOfTwoProjectsOneTask(): void
    {
        $this->open('pdo_sqlite', 'WAL');
        $this->shares = ['alpha' => 50, 'beta' => 50];
        $slotTwo = $this->handlerOn($this->second, $this->picking(['alpha' => 7, 'beta' => 9]));
        $refused = false;
        $slotTwoFills = static function () use ($slotTwo, &$refused): void {
            try {
                $slotTwo(new FillBuildSlot(2));
            } catch (RetryableException) {
                $refused = true;
            }
        };

        $this->handlerOn($this->first, $this->picking(['alpha' => 7, 'beta' => 9]), beforeTheStartIsChecked: $slotTwoFills)(new FillBuildSlot(1));
        $slotTwo(new FillBuildSlot(2));

        self::assertTrue($refused);
        self::assertSame(['alpha#7', 'beta#9'], $this->projectsAndTasksInSlots());
    }

    // Forced order: slot 2 starts alpha's task 8 and commits after slot 1 read the starts and ordered the projects, and before slot 1's claim. Slot 1's claim then finds another start under the write lock, rolls back and orders again, so beta gets the slot instead of a second alpha task.
    public function testASlotWhoseOrderAnotherSlotChangedBeforeItsClaimGivesTheSlotToTheOtherProject(): void
    {
        $slotTwoFills = function (): void {
            $this->handlerOn($this->second, $this->picking(['alpha' => 8, 'beta' => 9]))(new FillBuildSlot(2));
        };
        $this->open('pdo_sqlite', 'WAL', $slotTwoFills);
        $this->shares = ['alpha' => 50, 'beta' => 50];

        $this->handlerOn($this->first, $this->picking(['alpha' => 7, 'beta' => 9]))(new FillBuildSlot(1));

        self::assertSame(['beta#9', 'alpha#8'], $this->projectsAndTasksInSlots());
        self::assertSame('waiting', $this->first->fetchOne('SELECT state FROM lane_task WHERE task = 7'));
    }

    protected function tearDown(): void
    {
        $this->second->close();
        $this->first->close();
        array_map(unlink(...), array_filter([$this->file, $this->file.'-wal', $this->file.'-shm'], is_file(...)));

        parent::tearDown();
    }

    // No busy timeout, so a refusal that an install waits out is reported at once: one process cannot wait for itself. The hook runs once, when the first connection first records a task, which is after its slot read the starts and before its claim.
    /**
     * @param 'pdo_sqlite'|'sqlite3' $driver
     */
    private function open(string $driver, string $journal, ?Closure $beforeTheFirstRecordsATask = null): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'lane');
        $this->first = DriverManager::getConnection(['driver' => $driver, 'path' => $this->file], $this->hooked($beforeTheFirstRecordsATask));
        $this->second = DriverManager::getConnection(['driver' => $driver, 'path' => $this->file]);
        $this->first->fetchOne('PRAGMA journal_mode='.$journal);
        $this->first->executeStatement('PRAGMA busy_timeout=0');
        $this->second->executeStatement('PRAGMA busy_timeout=0');
        $manager = $this->managerOn($this->first);
        new SchemaTool($manager)->createSchema([$manager->getClassMetadata(LaneTask::class), $manager->getClassMetadata(BuildSlot::class), $manager->getClassMetadata(BuildStart::class)]);
    }

    private function hooked(?Closure $beforeTheFirstRecordsATask): Configuration
    {
        $configuration = new Configuration();
        if (!$beforeTheFirstRecordsATask instanceof Closure) {
            return $configuration;
        }

        $ran = false;
        $onPrepare = static function (string $sql) use ($beforeTheFirstRecordsATask, &$ran): void {
            if ($ran || !str_starts_with($sql, 'INSERT INTO lane_task')) {
                return;
            }

            $ran = true;
            $beforeTheFirstRecordsATask();
        };

        return $configuration->setMiddlewares([new readonly class($onPrepare) implements Middleware {
            public function __construct(private Closure $onPrepare)
            {
            }

            public function wrap(Driver $driver): Driver
            {
                return new class($driver, $this->onPrepare) extends AbstractDriverMiddleware {
                    public function __construct(Driver $driver, private readonly Closure $onPrepare)
                    {
                        parent::__construct($driver);
                    }

                    public function connect(#[SensitiveParameter] array $params): DriverConnection
                    {
                        return new class(parent::connect($params), $this->onPrepare) extends AbstractConnectionMiddleware {
                            public function __construct(DriverConnection $connection, private readonly Closure $onPrepare)
                            {
                                parent::__construct($connection);
                            }

                            public function prepare(string $sql): Statement
                            {
                                ($this->onPrepare)($sql);

                                return parent::prepare($sql);
                            }
                        };
                    }
                };
            }
        }]);
    }

    /**
     * @param array<string, int> $taskOf
     */
    private function picking(array $taskOf): WorkSource
    {
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturnCallback(static fn (string $project): WorkPick => WorkPick::picked(new Task($taskOf[$project], 'Task', null, null, TaskPriority::Normal)));

        return $source;
    }

    /**
     * @return list<string>
     */
    private function projectsAndTasksInSlots(): array
    {
        $slots = [];
        // Joined here, because the engines disagree on what || means.
        foreach ($this->first->fetchAllNumeric('SELECT b.project, l.task FROM build_slot b JOIN lane_task l ON l.id = b.task ORDER BY b.number') as [$project, $task]) {
            self::assertIsString($project);
            self::assertIsNumeric($task);
            $slots[] = $project.'#'.$task;
        }

        return $slots;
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

        return new FillBuildSlotHandler($source, new BuildSlots($connection), new LaneTasks($manager), new BuildStarts($connection, new MockClock()), $manager, new LockFactory(new InMemoryStore()), $interleaved, 2, $this->shares);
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

            return WorkPick::picked(new Task(7, 'Task', null, null, TaskPriority::Normal));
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

    private function managerOn(Connection $connection): EntityManagerInterface
    {
        $shared = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $shared);

        return new EntityManager($connection, $shared->getConfiguration());
    }
}
