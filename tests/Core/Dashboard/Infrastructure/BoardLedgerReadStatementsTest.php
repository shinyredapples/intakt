<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Intakt\Core\Dashboard\Domain\BuildTask;
use Intakt\Core\Dashboard\Domain\CurrentBuildTask;
use Intakt\Core\Dashboard\Infrastructure\BoardLedgerMoment;
use Intakt\Core\Dashboard\Infrastructure\BoardLedgerRead;
use Intakt\Core\Dashboard\Infrastructure\CurrentBuildState;
use Intakt\Core\Dashboard\Infrastructure\CurrentBuildTasks;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Ledger\Domain\ProjectionPosition;
use Intakt\Core\Ledger\Infrastructure\DoctrineLedgerProjections;
use Intakt\Tests\Support\ObservedConnection;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

// On a connection of its own, so the statements the board sends are seen one by one: the engines other than SQLite are only named, because their isolation statements are recorded and not run.
#[CoversClass(BoardLedgerRead::class)]
#[CoversClass(CurrentBuildTasks::class)]
#[CoversClass(DoctrineLedgerProjections::class)]
#[UsesClass(BoardLedgerMoment::class)]
#[UsesClass(CurrentBuildState::class)]
#[UsesClass(BuildTask::class)]
#[UsesClass(CurrentBuildTask::class)]
final class BoardLedgerReadStatementsTest extends TestCase
{
    private const int HISTORY = 16227;

    private ObservedConnection $connection;

    // Seeded straight into the tables, because only a warm read's statements count here: a reviewer's probe in #5085 found the freshness check counting every build step twice per board.
    public function testAWarmBoardReadDoesNotStepThroughTheBuildHistory(): void
    {
        $this->connection->executeStatement('WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < '.self::HISTORY.") INSERT INTO ledger_event SELECT i, 'build_step_ended' FROM n");
        $this->connection->insert(ProjectionPosition::TABLE, ['name' => CurrentBuildState::class, 'position' => self::HISTORY, 'applied_rows' => self::HISTORY]);
        $this->connection->insert(CurrentBuildTask::TABLE, new CurrentBuildTask(CurrentBuildTask::keyOf('widgets', '1'), 'widgets', '1', '[]', true, 1, self::HISTORY)->row(), CurrentBuildTask::rowTypes());

        $tasks = $this->boardRead()->now()->tasks;

        self::assertEquals([new BuildTask('widgets', '1', true)], $tasks);
        self::assertNotSame([], $this->connection->ledgerPlans);
        self::assertSame([], array_values(array_filter(
            $this->connection->ledgerPlans,
            static fn (array $plan): bool => in_array('AggStep', $plan, true) && in_array('Next', $plan, true),
        )));
    }

    public function testOnMysqlTheBoardAsksForOneSnapshotBeforeItsTransactionBegins(): void
    {
        $this->connection->namedPlatform = new MySQLPlatform();

        $this->boardRead()->now();

        self::assertSame(['SET TRANSACTION ISOLATION LEVEL REPEATABLE READ', 'BEGIN'], $this->connection->statements);
    }

    public function testOnPostgresqlTheBoardAsksForOneSnapshotAsItsTransactionsFirstStatement(): void
    {
        $this->connection->namedPlatform = new PostgreSQLPlatform();

        $this->boardRead()->now();

        self::assertSame(['BEGIN', 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'], $this->connection->statements);
    }

    // A nested transaction is a savepoint that keeps its outer transaction's level, which on these engines may be read committed, where the two reads would see two moments.
    public function testInsideAnOpenTransactionOnMysqlOrPostgresqlTheBoardRefusesToRead(): void
    {
        $refused = [];

        foreach ([new MySQLPlatform(), new PostgreSQLPlatform()] as $platform) {
            try {
                $this->readInsideATransactionOn($platform);
            } catch (LogicException $refusal) {
                $refused[] = $refusal->getMessage();
            }
        }

        self::assertSame(array_fill(0, 2, 'The board reads the ledger in a transaction of its own, because it cannot set the isolation level of a transaction it did not open.'), $refused);
        self::assertNotContains('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ', $this->connection->statements);
    }

    // SQLite keeps one snapshot per transaction, so a savepoint in an open one still reads one moment.
    public function testInsideAnOpenTransactionOnSqliteTheBoardReadsInASavepoint(): void
    {
        $this->readInsideATransactionOn(new SQLitePlatform());

        self::assertSame(['BEGIN', 'BEGIN'], $this->connection->statements);
    }

    protected function setUp(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true, 'wrapperClass' => ObservedConnection::class]);
        self::assertInstanceOf(ObservedConnection::class, $connection);
        $this->connection = $connection;
        $connection->executeStatement('CREATE TABLE ledger_event (position INTEGER PRIMARY KEY, kind TEXT)');
        $connection->executeStatement('CREATE INDEX ledger_event_kind_position ON ledger_event (kind, position)');
        $connection->executeStatement('CREATE TABLE '.ProjectionPosition::TABLE.' (name TEXT PRIMARY KEY, position INTEGER, applied_rows INTEGER)');
        // In the mapping's column order with its index, because a table without the runs before the shown fields would hide a read that steps through them (#5085).
        $connection->executeStatement('CREATE TABLE '.CurrentBuildTask::TABLE.' (task_key TEXT PRIMARY KEY, project TEXT, task TEXT, runs TEXT, in_flight BOOLEAN, shown_first INTEGER, shown_last INTEGER)');
        $connection->executeStatement('CREATE INDEX '.CurrentBuildTask::SHOWN_INDEX.' ON '.CurrentBuildTask::TABLE.' (in_flight, shown_first, shown_last, task_key)');
    }

    private function readInsideATransactionOn(AbstractPlatform $platform): void
    {
        $this->connection->namedPlatform = $platform;
        $this->connection->beginTransaction();

        try {
            $this->boardRead()->now();
        } finally {
            $this->connection->rollBack();
        }
    }

    private function boardRead(): BoardLedgerRead
    {
        $ledger = self::createStub(Ledger::class);
        $ledger->method('readOfKinds')->willReturn(new RecordedEvents([]));
        $state = new CurrentBuildState($this->connection);

        return new BoardLedgerRead($this->connection, $ledger, new CurrentBuildTasks($this->connection, new DoctrineLedgerProjections($this->connection), $state, $ledger));
    }
}
