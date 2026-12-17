<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ledger;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RemoveReplayedEvents;
use Intakt\Core\Ledger\Domain\ProjectionPosition;
use Intakt\Core\Ledger\Infrastructure\DoctrineLedger;
use Intakt\Core\Ledger\Infrastructure\DoctrineLedgerProjections;
use Intakt\Core\Ledger\UseCase\RemoveReplayedEvents\RemoveReplayedEventsHandler;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PDO;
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
#[UsesClass(RemoveReplayedEvents::class)]
#[UsesClass(RemoveReplayedEventsHandler::class)]
final class DoctrineLedgerProjectionsOnSqliteTest extends KernelTestCase
{
    // Converted on insert, because the ledger stores its id as a UUID and its time in UTC.
    private const array ROW_TYPES = ['id' => 'uuid', 'recorded_at' => 'utc_datetime_immutable'];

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

    public function testAnAppendBelowTheAppliedPositionLeavesTheStateAndItsPositionAsTheyWereAndMarksItBehind(): void
    {
        $first = $this->append(LedgerEventKind::ReviewStarted, 'first');
        $second = $this->append(LedgerEventKind::ReviewStarted, 'second');
        $this->projections->catchUp($this->projection);

        $this->connection->transactional(function () use ($first): void {
            $this->projections->catchUpWith($this->projection, $first);
        });

        self::assertSame([[$first, '"first"'], [$second, '"second"']], $this->projection->applied);
        self::assertSame(1, $this->projection->forgotten);
        self::assertSame([$second, ProjectionPosition::BEHIND], [$this->appliedPosition(), $this->appliedRows()]);
        self::assertFalse($this->projections->isCaughtUp($this->projection));
    }

    // SQLite applies it in the append, because the transaction that holds its write lock reads every commit; another engine leaves it to the next catch-up, because the append's snapshot may predate another writer's commit. Both end with every row applied and the state never forgotten.
    public function testAnAppendAboveTheAppliedOnesAppliesItsRowOnSqliteAndLeavesItToTheNextCatchUpElsewhere(): void
    {
        $sqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;
        $this->storeWithoutTheListener(1, 'first');
        $this->projections->catchUp($this->projection);
        $this->storeWithoutTheListener(2, 'second');

        $this->connection->transactional(function (): void {
            $this->projections->catchUpWith($this->projection, 2);
        });
        $both = [[1, '"first"'], [2, '"second"']];
        self::assertSame($sqlite ? [$both, 2] : [[[1, '"first"']], 1], [$this->projection->applied, $this->appliedPosition()]);

        $this->projections->catchUp($this->projection);

        self::assertSame([$both, 1, 2], [$this->projection->applied, $this->projection->forgotten, $this->appliedPosition()]);
    }

    // SQLite builds it in the append, because its write lock admits one writer; another engine leaves it to the next catch-up, which adds the position outside any transaction. Both end with every row applied.
    public function testTheFirstAppendOfAProjectionNeverAppliedBuildsItsStateOnSqliteAndLeavesItToTheNextCatchUpElsewhere(): void
    {
        $sqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;
        $this->storeWithoutTheListener(1, 'first');
        $this->storeWithoutTheListener(2, 'second');

        $this->connection->transactional(function (): void {
            $this->projections->catchUpWith($this->projection, 2);
        });
        $both = [[1, '"first"'], [2, '"second"']];
        self::assertSame($sqlite ? [$both, 2] : [[], null], [$this->projection->applied, $this->appliedPosition()]);

        $this->projections->catchUp($this->projection);

        self::assertSame([$both, 2, 2], [$this->projection->applied, $this->appliedPosition(), $this->appliedRows()]);
    }

    // Forced order on two connections: this append runs first, and another writer then adds the projection's first position while this transaction is still open. On an engine with row locks this append took no lock on the missing position, so the insert does not wait (two such locks on InnoDB, taken before either insert, would deadlock); on SQLite this append holds the write lock and has built the state, so the other writer is refused at once.
    public function testAFirstAppendInsideATransactionTakesNoLockThatAnotherWritersFirstPositionWaitsFor(): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $other = DriverManager::getConnection($this->connection->getParams());
        $other->executeStatement(match (true) {
            $platform instanceof SQLitePlatform => 'PRAGMA busy_timeout = 0',
            $platform instanceof PostgreSQLPlatform => "SET lock_timeout = '1s'",
            default => 'SET SESSION innodb_lock_wait_timeout = 1',
        });
        $this->storeWithoutTheListener(1, 'first');

        try {
            $this->connection->beginTransaction();
            $this->projections->catchUpWith($this->projection, 1);
            $added = $this->addedOn($other);
            $this->connection->commit();
        } finally {
            $other->close();
        }

        self::assertSame($platform instanceof SQLitePlatform ? [false, [[1, '"first"']]] : [true, []], [$added, $this->projection->applied]);

        $this->projections->catchUp($this->projection);

        self::assertSame([[[1, '"first"']], 1, 1], [$this->projection->applied, $this->appliedPosition(), $this->appliedRows()]);
    }

    // SQLite builds the state again inside an open transaction, because its write lock waits for every reader; another engine leaves the late row to the next catch-up. Both end with every row applied. The third row is newer than the applied one, so the catch-up does not stop at its check.
    public function testACatchUpInsideAnOpenTransactionAppliesALateRowOnSqliteAndLeavesItToTheNextOneElsewhere(): void
    {
        $this->storeWithoutTheListener(2, 'second');
        $this->projections->catchUp($this->projection);
        $this->storeWithoutTheListener(1, 'first');
        $this->storeWithoutTheListener(3, 'third');

        $this->connection->transactional(function (): void {
            $this->projections->catchUp($this->projection);
        });
        $all = [[1, '"first"'], [2, '"second"'], [3, '"third"']];
        self::assertSame($this->connection->getDatabasePlatform() instanceof SQLitePlatform ? $all : [[2, '"second"']], $this->projection->applied);

        $this->projections->catchUp($this->projection);

        self::assertSame($all, $this->projection->applied);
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
        // Only SQLite applies in the append; another engine leaves both rows to the next catch-up.
        self::assertSame([$sqlite, 1, $sqlite ? $rows : [[1, '"first"']]], [$refused, $this->projection->forgotten, $this->projection->applied]);
        // Or marked behind, because on a transaction snapshot (InnoDB's repeatable read) the append's count misses the other writer's row.
        self::assertContains($this->appliedRows(), [$this->rowsUpToTheAppliedPosition(), ProjectionPosition::BEHIND]);

        $behind = ProjectionPosition::BEHIND === $this->appliedRows();

        $this->projections->catchUp($this->projection);

        // Built once more when the append marked the state behind, because a rebuild is how the late row reaches a state that already applied a newer one.
        self::assertSame([$behind ? 2 : 1, $rows], [$this->projection->forgotten, $this->projection->applied]);
        self::assertSame([3, count($rows)], [$this->appliedPosition(), $this->appliedRows()]);
    }

    // Forced order on two connections: this one's transaction reads first, then the other writer adds the projection's first position and commits: in an append on SQLite, whose commit is refused, so this append builds the state; elsewhere in a catch-up, the one door that adds a position there. Elsewhere this transaction's snapshot hides that position (PostgreSQL at repeatable read, InnoDB's repeatable read), so the append leaves its row to the next catch-up instead of inserting a position the unique index refuses.
    public function testAFirstAppendRacingAnotherWritersFirstPositionNeverFails(): void
    {
        $platform = $this->connection->getDatabasePlatform();
        if ($platform instanceof SQLitePlatform) {
            // Set here, because the mode stays in the shared file: in the write-ahead mode another test leaves, the other writer's commit succeeds.
            self::assertSame('delete', $this->connection->fetchOne('PRAGMA journal_mode=DELETE'));
        }
        $other = DriverManager::getConnection($this->connection->getParams());
        if ($platform instanceof SQLitePlatform) {
            $other->executeStatement('PRAGMA busy_timeout = 0');
        }
        $this->storeWithoutTheListener(1, 'first');

        try {
            $this->connection->beginTransaction();
            if ($platform instanceof PostgreSQLPlatform) {
                $this->connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }
            $this->connection->fetchOne('SELECT COUNT(*) FROM ledger_event');
            if ($platform instanceof SQLitePlatform) {
                $other->beginTransaction();
                new DoctrineLedgerProjections($other)->catchUpWith(new RecordingProjection(), 1);
                $this->refusedCommit($other);
            } else {
                new DoctrineLedgerProjections($other)->catchUp(new RecordingProjection());
            }
            $this->storeWithoutTheListener(2, 'second');
            $refused = $this->refusedAppend();
        } finally {
            $other->close();
        }

        self::assertFalse($refused);
        self::assertSame($platform instanceof SQLitePlatform ? 2 : 1, $this->appliedPosition());
        self::assertSame($this->rowsUpToTheAppliedPosition(), $this->appliedRows());

        $this->projections->catchUp($this->projection);

        self::assertSame([2, 2], [$this->appliedPosition(), $this->appliedRows()]);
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

    // On SQLite the migration's trigger marks the state behind in the writer's own statement, so the next catch-up builds it again from every row.
    public function testARowNumberedBelowTheAppliedOnesStoredWithoutTheListenerIsAppliedByTheNextCatchUpOnSqlite(): void
    {
        $this->requireTheTrigger();
        $this->storeWithoutTheListener(2, 'second');
        $this->projections->catchUp($this->projection);
        $this->storeWithoutTheListener(1, 'first');

        self::assertFalse($this->projections->isCaughtUp($this->projection));

        $this->projections->catchUp($this->projection);

        self::assertSame([[1, '"first"'], [2, '"second"']], $this->projection->applied);
        self::assertSame(2, $this->projection->forgotten);
        self::assertTrue($this->projections->isCaughtUp($this->projection));
    }

    public function testAnAppendThroughTheLedgerAboveTheAppliedOnesIsAppliedWithoutForgettingTheStateWithTheTriggerOnSqlite(): void
    {
        $this->requireTheTrigger();
        $this->append(LedgerEventKind::ReviewStarted, 'first');
        $this->projections->catchUp($this->projection);

        $second = $this->append(LedgerEventKind::ReviewStarted, 'second');
        self::assertSame([$second - 1, 1], [$this->appliedPosition(), $this->appliedRows()]);
        $this->projection->applied = [];

        $this->projections->catchUp($this->projection);

        self::assertSame([[$second, '"second"']], $this->projection->applied);
        self::assertSame(1, $this->projection->forgotten);
    }

    public function testARowOfAnotherKindStoredAboveTheAppliedOnesLeavesTheStateCaughtUpWithTheTriggerOnSqlite(): void
    {
        $this->requireTheTrigger();
        $this->storeWithoutTheListener(1, 'first');
        $this->projections->catchUp($this->projection);

        $this->connection->insert('ledger_event', $this->rowOf(LedgerEventKind::JudgeDone, 2, 'other kind'), self::ROW_TYPES);

        self::assertSame([1, 1], [$this->appliedPosition(), $this->appliedRows()]);
        self::assertTrue($this->projections->isCaughtUp($this->projection));
    }

    // Without the trigger, as on the engines that have none: a writer without the listener leaves no mark, and the check does not count the kind's rows, so the row waits until a newer row of its kind moves the newest position.
    public function testARowNumberedBelowTheAppliedOnesStoredWithoutTheListenerOrTheTriggerIsAppliedByTheCatchUpAfterTheNextRowOfItsKind(): void
    {
        $this->storeWithoutTheListener(2, 'second');
        $this->projections->catchUp($this->projection);
        $this->storeWithoutTheListener(1, 'first');
        $this->projections->catchUp($this->projection);
        self::assertSame([[2, '"second"']], $this->projection->applied);
        $this->storeWithoutTheListener(3, 'third');

        $this->projections->catchUp($this->projection);

        self::assertSame([[1, '"first"'], [2, '"second"'], [3, '"third"']], $this->projection->applied);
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
        self::assertEquals([2, ProjectionPosition::BEHIND], $this->connection->fetchNumeric('SELECT position, applied_rows FROM '.ProjectionPosition::TABLE));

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

    public function testAStateThatHoldsEveryRowOfItsKindIsCaughtUp(): void
    {
        $this->storeWithoutTheListener(1, 'first');
        $this->projections->catchUp($this->projection);
        // Stored at its position like the first row, because an append would take the ledger's own next position, which on PostgreSQL's sequence is still 1.
        $this->connection->insert('ledger_event', $this->rowOf(LedgerEventKind::JudgeDone, 2, 'other kind'), self::ROW_TYPES);

        self::assertTrue($this->projections->isCaughtUp($this->projection));
    }

    public function testARowOfItsKindStoredAfterTheCatchUpLeavesTheStateBehindWithoutApplyingIt(): void
    {
        $this->storeWithoutTheListener(1, 'first');
        $this->projections->catchUp($this->projection);
        $this->storeWithoutTheListener(2, 'second');

        self::assertFalse($this->projections->isCaughtUp($this->projection));
        self::assertSame([[1, '"first"']], $this->projection->applied);
        self::assertSame(1, $this->appliedPosition());
    }

    // Through the late row's own append, because it finds its row below the applied position on every engine, whatever its snapshot shows.
    public function testARowCommittedLateBelowTheAppliedPositionLeavesTheStateBehind(): void
    {
        $this->storeWithoutTheListener(2, 'second');
        $this->projections->catchUp($this->projection);
        $this->storeWithoutTheListener(1, 'first');

        $this->connection->transactional(function (): void {
            $this->projections->catchUpWith($this->projection, 1);
        });

        self::assertFalse($this->projections->isCaughtUp($this->projection));
    }

    // A removal marks the state behind at whatever position it stood, 0 included, and an append's snapshot may predate the removal (InnoDB's repeatable read), so a build from it would bring the removed rows back as current; the append leaves it to the next catch-up, which reads after the removal.
    public function testAnAppendLeavesAStateARemovalMarkedBehindAtPositionZeroToTheNextCatchUp(): void
    {
        $this->storeWithoutTheListener(1, 'first');
        $this->connection->insert(ProjectionPosition::TABLE, new ProjectionPosition(RecordingProjection::class, 0, ProjectionPosition::BEHIND)->row());

        $this->connection->transactional(function (): void {
            $this->projections->catchUpWith($this->projection, 1);
        });

        self::assertSame([[], 0, ProjectionPosition::BEHIND], [$this->projection->applied, $this->appliedPosition(), $this->appliedRows()]);

        $this->projections->catchUp($this->projection);

        self::assertSame([[1, '"first"']], $this->projection->applied);
    }

    // Forced order on two connections: this append's transaction reads first, then the other connection removes the demo row and catches up, which builds the state again without it and clears the mark, and only then does this append store its row. On InnoDB's repeatable read this transaction's snapshot still holds the removed row, so an append that applied rows read through it would bring the row back into a state its position then calls caught up. SQLite's write lock waits for every reader, so there the removal's commit is refused and the race cannot happen; PostgreSQL's read committed reads each statement after the removal.
    public function testAnAppendWhoseSnapshotPredatesARemovalNeverBringsTheRemovedRowsBack(): void
    {
        $platform = $this->connection->getDatabasePlatform();
        if ($platform instanceof SQLitePlatform) {
            // Set here, because the mode stays in the shared file: in the write-ahead mode another test leaves, the removal's commit succeeds and this append's stale snapshot is refused instead.
            self::assertSame('delete', $this->connection->fetchOne('PRAGMA journal_mode=DELETE'));
        }
        $other = DriverManager::getConnection($this->connection->getParams());
        if ($platform instanceof SQLitePlatform) {
            $other->executeStatement('PRAGMA busy_timeout = 0');
        }
        $demo = $this->rowOf(LedgerEventKind::ReviewStarted, 1, 'demo');
        $this->connection->insert('ledger_event', $demo, self::ROW_TYPES);
        $this->projections->catchUp($this->projection);
        $removed = false;

        try {
            if ($platform instanceof AbstractMySQLPlatform) {
                $this->connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }
            $this->connection->beginTransaction();
            $this->connection->fetchOne('SELECT COUNT(*) FROM ledger_event');
            $removed = $this->removedOn($other, $demo['id']);
            $this->storeWithoutTheListener(2, 'live');
            $this->projections->catchUpWith($this->projection, 2);
            $this->connection->commit();
        } finally {
            $other->close();
        }

        self::assertSame(!$platform instanceof SQLitePlatform, $removed);
        $this->projections->catchUp($this->projection);

        self::assertSame($removed ? [[2, '"live"']] : [[1, '"demo"'], [2, '"live"']], $this->projection->applied);
        self::assertTrue($this->projections->isCaughtUp($this->projection));
    }

    // Forced order on two connections: the other one holds a reader's lock, so SQLite refuses the catch-up's COMMIT as busy at once and keeps its transaction open, while DBAL already counts it as ended; left open, the write lock would refuse every later writer on the install.
    public function testACatchUpWhoseCommitIsRefusedLeavesNoTransactionOpen(): void
    {
        if (!$this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('Only SQLite refuses a COMMIT as busy and keeps its transaction open.');
        }
        // Set here, because the mode stays in the shared file: in the write-ahead mode another test leaves, a reader does not hold back the commit.
        self::assertSame('delete', $this->connection->fetchOne('PRAGMA journal_mode=DELETE'));
        $wait = $this->connection->fetchOne('PRAGMA busy_timeout');
        $this->connection->executeStatement('PRAGMA busy_timeout = 0');
        $this->storeWithoutTheListener(1, 'first');
        $reader = DriverManager::getConnection($this->connection->getParams());
        $refused = false;

        try {
            $reader->beginTransaction();
            $reader->fetchOne('SELECT COUNT(*) FROM ledger_event');
            $this->projections->catchUp($this->projection);
        } catch (Exception) {
            // Any refusal, because DBAL's transactional() reports the busy commit as the failure of its own rollback (NoActiveTransaction).
            $refused = true;
        } finally {
            $reader->close();
            $this->connection->executeStatement('PRAGMA busy_timeout = '.(is_numeric($wait) ? (int) $wait : 0));
        }

        $native = $this->connection->getNativeConnection();
        self::assertInstanceOf(PDO::class, $native);
        self::assertSame([true, false], [$refused, $native->inTransaction()]);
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

    private function requireTheTrigger(): void
    {
        if (!$this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('Only SQLite marks a row stored below a kept state through a trigger.');
        }

        BelowProjectionTrigger::in($this->connection);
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

    // Rolled back on a refusal, because the refused append leaves its transaction open for the caller to end, as the flush that stores a ledger row would.
    private function refusedAppend(): bool
    {
        try {
            $this->projections->catchUpWith($this->projection, 2);
            $this->connection->commit();

            return false;
        } catch (UniqueConstraintViolationException) {
            $this->connection->rollBack();

            return true;
        }
    }

    // Removed and caught up on the other connection, with the same recorded state as this one, as the kept table serves every connection; false when SQLite refuses the removal's commit while this connection reads.
    private function removedOn(Connection $connection, mixed $event): bool
    {
        self::assertInstanceOf(Uuid::class, $event);

        try {
            new RemoveReplayedEventsHandler($connection)(new RemoveReplayedEvents([$event]));
        } catch (Exception) {
            // Any refusal, because DBAL's transactional() reports the busy commit as the failure of its own rollback (NoActiveTransaction); closed, because SQLite still holds the refused transaction's lock.
            $connection->close();

            return false;
        }
        new DoctrineLedgerProjections($connection)->catchUp($this->projection);

        return true;
    }

    // Through its own statement outside a transaction, because that is how catchUp() adds a position, so a lock the append holds shows as a refusal here.
    private function addedOn(Connection $connection): bool
    {
        try {
            $connection->insert(ProjectionPosition::TABLE, new ProjectionPosition(RecordingProjection::class, 0, 0)->row());

            return true;
        } catch (LockWaitTimeoutException) {
            return false;
        }
    }

    // Straight into the ledger's table at a given position, because that is how a writer without the listener leaves a row its transaction numbered before a later one committed.
    private function storeWithoutTheListener(int $position, string $payload, ?Connection $connection = null): void
    {
        ($connection ?? $this->connection)->insert('ledger_event', $this->rowOf(LedgerEventKind::ReviewStarted, $position, $payload), self::ROW_TYPES);
    }

    /**
     * @return array<string, mixed>
     */
    private function rowOf(LedgerEventKind $kind, int $position, string $payload): array
    {
        return ['position' => $position, 'id' => Uuid::v7(), 'kind' => $kind->value, 'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'recorded_at' => new DateTimeImmutable('2026-12-14 08:00:00'), 'subject' => null];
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
