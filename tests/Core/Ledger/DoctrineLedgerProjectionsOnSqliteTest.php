<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ledger;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Domain\ProjectionPosition;
use Intakt\Core\Ledger\Infrastructure\DoctrineLedger;
use Intakt\Core\Ledger\Infrastructure\DoctrineLedgerProjections;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

#[Group('persistence')]
#[CoversClass(DoctrineLedgerProjections::class)]
#[CoversClass(ProjectionPosition::class)]
#[UsesClass(DoctrineLedger::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(LedgerEventKind::class)]
final class DoctrineLedgerProjectionsOnSqliteTest extends KernelTestCase
{
    private Connection $connection;

    private DoctrineLedger $ledger;

    private DoctrineLedgerProjections $projections;

    private RecordingProjection $projection;

    public function testACatchUpAppliesTheRowsOfItsKindInLedgerOrder(): void
    {
        $first = $this->append(LedgerEventKind::ReviewStarted, 'first');
        $this->append(LedgerEventKind::JudgeDone, 'other kind');
        $second = $this->append(LedgerEventKind::ReviewStarted, 'second');

        $this->projections->catchUp($this->projection);

        self::assertSame([[$first, '"first"'], [$second, '"second"']], $this->projection->applied);
        self::assertSame($second, $this->appliedPosition());
    }

    public function testASecondCatchUpAppliesOnlyTheRowsStoredSinceTheFirst(): void
    {
        $this->append(LedgerEventKind::ReviewStarted, 'first');
        $this->projections->catchUp($this->projection);
        $second = $this->append(LedgerEventKind::ReviewStarted, 'second');
        $this->projection->applied = [];

        $this->projections->catchUp($this->projection);

        self::assertSame([[$second, '"second"']], $this->projection->applied);
        self::assertSame(1, $this->projection->forgotten);
    }

    public function testACatchUpThatFindsNothingNewAppliesAndForgetsNothing(): void
    {
        $this->append(LedgerEventKind::ReviewStarted, 'first');
        $this->projections->catchUp($this->projection);
        $this->projection->applied = [];

        $this->projections->catchUp($this->projection);

        self::assertSame([], $this->projection->applied);
        self::assertSame(1, $this->projection->forgotten);
    }

    public function testAProjectionWithoutAnyRowOfItsKindWritesNoPosition(): void
    {
        $this->append(LedgerEventKind::JudgeDone, 'other kind');

        $this->projections->catchUp($this->projection);

        self::assertNull($this->appliedPosition());
        self::assertSame(0, $this->projection->forgotten);
    }

    public function testAnAppendBelowTheAppliedPositionLeavesTheStateAndItsPositionAsTheyWere(): void
    {
        $first = $this->append(LedgerEventKind::ReviewStarted, 'first');
        $second = $this->append(LedgerEventKind::ReviewStarted, 'second');
        $this->projections->catchUp($this->projection);

        $this->connection->transactional(function () use ($first): void {
            $this->projections->catchUpWith($this->projection, $first);
        });

        self::assertSame([[$first, '"first"'], [$second, '"second"']], $this->projection->applied);
        self::assertSame(1, $this->projection->forgotten);
        self::assertSame($second, $this->appliedPosition());
    }

    public function testAnAppendAboveTheAppliedOnesAppliesItsRowWithoutForgettingTheState(): void
    {
        $this->storeWithoutTheListener(1, 'first');
        $this->projections->catchUp($this->projection);
        $this->storeWithoutTheListener(2, 'second');

        $this->connection->transactional(function (): void {
            $this->projections->catchUpWith($this->projection, 2);
        });

        self::assertSame([[1, '"first"'], [2, '"second"']], $this->projection->applied);
        self::assertSame(1, $this->projection->forgotten);
        self::assertSame(2, $this->appliedPosition());
    }

    public function testTheFirstAppendOfAProjectionNeverAppliedBuildsItsState(): void
    {
        $this->storeWithoutTheListener(1, 'first');
        $this->storeWithoutTheListener(2, 'second');

        $this->connection->transactional(function (): void {
            $this->projections->catchUpWith($this->projection, 2);
        });

        self::assertSame([[1, '"first"'], [2, '"second"']], $this->projection->applied);
        self::assertSame(2, $this->appliedPosition());
    }

    // SQLite builds the state again inside an open transaction, because its write lock waits for every reader; another engine leaves the late row to the next catch-up. Both end with every row applied.
    public function testACatchUpInsideAnOpenTransactionAppliesALateRowOnSqliteAndLeavesItToTheNextOneElsewhere(): void
    {
        $this->storeWithoutTheListener(2, 'second');
        $this->projections->catchUp($this->projection);
        $this->storeWithoutTheListener(1, 'first');

        $this->connection->transactional(function (): void {
            $this->projections->catchUp($this->projection);
        });
        $both = [[1, '"first"'], [2, '"second"']];
        self::assertSame($this->connection->getDatabasePlatform() instanceof SQLitePlatform ? $both : [[2, '"second"']], $this->projection->applied);

        $this->projections->catchUp($this->projection);

        self::assertSame($both, $this->projection->applied);
    }

    // Forced order on two connections: this one's transaction reads first, so an engine that keeps one snapshot per transaction (InnoDB's repeatable read) holds a view without the other writer's row, which the other writer then commits with its position before this one appends. One recorded state serves both, as the kept table does, so a rebuild from the stale view would show as a lost row. SQLite has one writer, and its write lock waits for every reader, so there the other writer's commit is refused: its row and its state are rolled back, so it records into a state of its own.
    public function testAnAppendWhoseSnapshotPredatesAnotherWritersCommitDropsNoneOfItsRows(): void
    {
        $sqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;
        if ($sqlite) {
            // Set here, because the mode stays in the shared file: in the write-ahead mode another test leaves, the other writer's commit succeeds and this append's stale snapshot is refused instead.
            self::assertSame('delete', $this->connection->fetchOne('PRAGMA journal_mode=DELETE'));
        }
        $other = DriverManager::getConnection($this->connection->getParams());
        if ($sqlite) {
            $other->executeStatement('PRAGMA busy_timeout = 0');
        }
        $this->storeWithoutTheListener(1, 'first');
        $this->projections->catchUp($this->projection);

        try {
            $this->connection->beginTransaction();
            $this->connection->fetchOne('SELECT COUNT(*) FROM ledger_event');
            $other->beginTransaction();
            $this->storeWithoutTheListener(2, 'second', $other);
            new DoctrineLedgerProjections($other)->catchUpWith($sqlite ? new RecordingProjection() : $this->projection, 2);
            $refused = $this->refusedCommit($other);
            $this->storeWithoutTheListener(3, 'third');
            $this->projections->catchUpWith($this->projection, 3);
            $this->connection->commit();
        } finally {
            $other->close();
        }

        $rows = $sqlite ? [[1, '"first"'], [3, '"third"']] : [[1, '"first"'], [2, '"second"'], [3, '"third"']];
        // Only the rows all engines agree on, because on a statement snapshot (PostgreSQL's read committed) the append already sees the second row and applies the third.
        self::assertSame([$sqlite, 1, array_slice($rows, 0, 2)], [$refused, $this->projection->forgotten, array_slice($this->projection->applied, 0, 2)]);
        self::assertSame($this->rowsUpToTheAppliedPosition(), $this->appliedRows());

        $this->projections->catchUp($this->projection);

        self::assertSame([1, $rows], [$this->projection->forgotten, $this->projection->applied]);
        self::assertSame([3, count($rows)], [$this->appliedPosition(), $this->appliedRows()]);
    }

    public function testALedgerThatLostRowsAppliesTheRemainingRowsAgain(): void
    {
        $this->append(LedgerEventKind::ReviewStarted, 'first');
        $this->projections->catchUp($this->projection);
        $this->connection->update(ProjectionPosition::TABLE, ['position' => 1000], ['name' => RecordingProjection::class]);

        $this->projections->catchUp($this->projection);

        self::assertCount(1, $this->projection->applied);
        self::assertSame(2, $this->projection->forgotten);
    }

    public function testARowNumberedBelowTheAppliedOnesStoredWithoutTheListenerIsAppliedByTheNextCatchUp(): void
    {
        $this->storeWithoutTheListener(2, 'second');
        $this->projections->catchUp($this->projection);
        $this->storeWithoutTheListener(1, 'first');

        $this->projections->catchUp($this->projection);

        self::assertSame([[1, '"first"'], [2, '"second"']], $this->projection->applied);
        self::assertSame(2, $this->projection->forgotten);
    }

    public function testARowNumberedBelowTheAppliedOnesIsLeftByTheNextAppendToTheNextCatchUp(): void
    {
        $this->storeWithoutTheListener(2, 'second');
        $this->projections->catchUp($this->projection);
        $this->storeWithoutTheListener(1, 'first');
        $this->storeWithoutTheListener(3, 'third');

        $this->connection->transactional(function (): void {
            $this->projections->catchUpWith($this->projection, 3);
        });
        // Equal rather than same, because engines return the numbers as text or as integers.
        self::assertEquals([2, 1], $this->connection->fetchNumeric('SELECT position, applied_rows FROM '.ProjectionPosition::TABLE));

        $this->projections->catchUp($this->projection);

        self::assertSame([[1, '"first"'], [2, '"second"'], [3, '"third"']], $this->projection->applied);
        self::assertEquals([3, 3], $this->connection->fetchNumeric('SELECT position, applied_rows FROM '.ProjectionPosition::TABLE));
    }

    public function testRowsAboveTheAppliedOnesAreAppliedWithoutForgettingTheState(): void
    {
        $this->storeWithoutTheListener(1, 'first');
        $this->projections->catchUp($this->projection);
        $this->storeWithoutTheListener(2, 'second');

        $this->projections->catchUp($this->projection);

        self::assertSame([[1, '"first"'], [2, '"second"']], $this->projection->applied);
        self::assertSame(1, $this->projection->forgotten);
    }

    protected function setUp(): void
    {
        EmptyDatabase::rowsIn(self::getContainer());
        $registry = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);
        $connection = $registry->getConnection();
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $this->ledger = new DoctrineLedger($registry, new MockClock('2026-12-14 08:00:00'));
        $this->projections = new DoctrineLedgerProjections($connection);
        $this->projection = new RecordingProjection();
    }

    private function append(LedgerEventKind $kind, string $payload): int
    {
        self::assertTrue($this->ledger->append(new LedgerEvent($kind, json_encode($payload, JSON_THROW_ON_ERROR)))->succeeded());
        $position = $this->connection->fetchOne('SELECT MAX(position) FROM ledger_event');
        self::assertIsNumeric($position);

        return (int) $position;
    }

    private function refusedCommit(Connection $connection): bool
    {
        try {
            $connection->commit();

            return false;
        } catch (LockWaitTimeoutException) {
            // Closed, because DBAL already counts the refused transaction as ended while SQLite still holds its lock (upstream/dbal-failed-commit-leaves-transaction-open).
            $connection->close();

            return true;
        }
    }

    // Straight into the ledger's table at a given position, because that is how a writer without the listener leaves a row its transaction numbered before a later one committed.
    private function storeWithoutTheListener(int $position, string $payload, ?Connection $connection = null): void
    {
        ($connection ?? $this->connection)->insert('ledger_event', ['position' => $position, 'id' => Uuid::v7(), 'kind' => LedgerEventKind::ReviewStarted->value, 'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'recorded_at' => new DateTimeImmutable('2026-12-14 08:00:00'), 'subject' => null], ['id' => 'uuid', 'recorded_at' => 'utc_datetime_immutable']);
    }

    private function rowsUpToTheAppliedPosition(): int
    {
        $rows = $this->connection->fetchOne('SELECT COUNT(*) FROM ledger_event WHERE kind = ? AND position <= ?', [LedgerEventKind::ReviewStarted->value, $this->appliedPosition()]);
        self::assertIsNumeric($rows);

        return (int) $rows;
    }

    private function appliedRows(): int
    {
        $rows = $this->connection->fetchOne('SELECT applied_rows FROM '.ProjectionPosition::TABLE.' WHERE name = ?', [RecordingProjection::class]);
        self::assertIsNumeric($rows);

        return (int) $rows;
    }

    private function appliedPosition(): ?int
    {
        $position = $this->connection->fetchOne('SELECT position FROM '.ProjectionPosition::TABLE.' WHERE name = ?', [RecordingProjection::class]);

        return is_numeric($position) ? (int) $position : null;
    }
}
