<?php

declare(strict_types=1);

namespace Intakt\Core\Ledger\Infrastructure;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerProjection;
use Intakt\Core\Ledger\Contract\LedgerProjections;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Domain\ProjectionPosition;
use PDO;
use PDOException;
use SQLite3;
use SQLite3Exception;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Uid\Uuid;

// Through the connection, because an append checks the state, and on SQLite applies its row, inside the flush that stores the ledger row, where the entity manager takes no new queries or work.
#[AsAlias(LedgerProjections::class)]
final readonly class DoctrineLedgerProjections implements LedgerProjections
{
    private const string RECORDED_AT_TYPE = 'utc_datetime_immutable';

    public function __construct(private Connection $connection)
    {
    }

    public function catchUp(LedgerProjection $projection): void
    {
        if ($this->isCaughtUp($projection)) {
            return;
        }

        if (!$this->readsEveryCommitOnceLocked()) {
            $this->catchUpWith($projection, $this->newestOf($projection));

            return;
        }

        $outer = $this->connection->getTransactionNestingLevel();
        try {
            $this->addPosition($projection);
            $this->connection->transactional(function () use ($projection): void {
                $applied = $this->lockedPositionOf($projection);
                if (null !== $applied) {
                    $this->applyAfter($projection, $this->needsAllRows($projection, $applied, $this->newestOf($projection)) ? $this->forgotten($projection) : $applied);
                }
            });
        } catch (Exception $refused) {
            $this->rollBackWhatTheRefusedCommitLeftOpen($outer);

            throw $refused;
        }
    }

    // Inside the transaction that stored the row at the given position, so the projection's state commits or rolls back with it. Only SQLite applies rows here, because its write lock waits for every reader, so the transaction that holds it reads every commit, a removal's too; it builds the state again only at position 0, because a state never applied is safe to build: a writer that keeps it would have left a position. Another engine only checks under the lock and marks the state behind, because its snapshot may predate another writer's commit (InnoDB's repeatable read): its count cannot tell a late row from rows its snapshot misses, and it may still hold rows a removal deleted after a reader had already built the state again and cleared the mark, so rows read through it would bring them back. The next catchUp() applies them in a transaction that reads after the lock. A state left behind is never built here, not even at position 0, because a removal marks it so.
    public function catchUpWith(LedgerProjection $projection, int $stored): void
    {
        $applied = $this->lockedAppliedOf($projection);

        if (null === $applied) {
            return;
        }

        if (ProjectionPosition::BEHIND === $applied[1] || (0 !== $applied[0] && $this->needsAllRows($projection, $applied, $stored))) {
            $this->markBehind($projection);

            return;
        }

        if (!$this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            return;
        }

        $this->applyAfter($projection, 0 === $applied[0] ? $this->forgotten($projection) : $applied);
    }

    // The applied position against the newest row of its kind, one step down the ledger's index on kind and position, so a reader asking on every request never counts the kind's history. A row committed late below the applied position does not move the newest one, so the append that finds it marks the state behind instead (markBehind()), and on SQLite a row stored there without the listener is marked by the trigger of migration Version20261216100000.
    public function isCaughtUp(LedgerProjection $projection): bool
    {
        [$position, $rows] = $this->appliedOf($projection);

        return ProjectionPosition::BEHIND !== $rows && $this->newestOf($projection) === $position;
    }

    // True where no transaction is open, because the one catchUp() opens reads the ledger first after it holds the lock, so its snapshot holds every row committed before; and on SQLite, whose write lock waits for every reader, so a transaction that holds it reads every commit.
    private function readsEveryCommitOnceLocked(): bool
    {
        return !$this->connection->isTransactionActive() || $this->connection->getDatabasePlatform() instanceof SQLitePlatform;
    }

    private function newestOf(LedgerProjection $projection): int
    {
        return $this->numberOf($this->connection->fetchOne('SELECT position FROM ledger_event WHERE kind = ? ORDER BY position DESC LIMIT 1', [$projection->kind()->value]));
    }

    /**
     * @return array{int, int}
     */
    private function appliedOf(LedgerProjection $projection): array
    {
        $applied = $this->connection->fetchNumeric('SELECT position, applied_rows FROM '.ProjectionPosition::TABLE.' WHERE name = ?', [$projection::class]);

        return [$this->numberOf($applied[0] ?? null), $this->numberOf($applied[1] ?? null)];
    }

    // Under the lock of the projection's position, so two writers never apply the same rows, and every row of the kind committed before the lock is read. Only SQLite adds a missing position inside the append, because its write lock admits one writer; on another engine two locking reads of a missing row take gap locks that let neither insert it (InnoDB's repeatable read), so a missing position is not locked there, and the state is left for catchUp(), which adds the position outside any transaction. That append then holds no lock a catch-up waits for, so its row could commit below a position a reader applied meanwhile with no mark; a migration adds the board's build state before any step is stored, so its appends never take this path.
    /**
     * @return ?array{int, int}
     */
    private function lockedAppliedOf(LedgerProjection $projection): ?array
    {
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            return $this->lockedPositionOf($projection) ?? $this->addedPositionOf($projection);
        }

        return false === $this->connection->fetchOne('SELECT 1 FROM '.ProjectionPosition::TABLE.' WHERE name = ?', [$projection::class]) ? null : $this->lockedPositionOf($projection);
    }

    // Before catchUp() opens its transaction, so its insert takes no lock that another writer's insert of the same position waits for past its own statement; a refused insert means another writer added it first. On SQLite inside an open transaction, the savepoint keeps a refusal from ending it.
    private function addPosition(LedgerProjection $projection): void
    {
        try {
            $this->connection->transactional(static fn (Connection $connection): int|string => $connection->insert(ProjectionPosition::TABLE, new ProjectionPosition($projection::class, 0, 0)->row()));
        } catch (UniqueConstraintViolationException) {
        }
    }

    /**
     * @return ?array{int, int}
     */
    private function lockedPositionOf(LedgerProjection $projection): ?array
    {
        // An update that changes nothing, because on SQLite it takes the database's write lock, which a select does not take; on the other engines the locking read below takes the row's lock and reads its latest committed version.
        $this->connection->executeStatement('UPDATE '.ProjectionPosition::TABLE.' SET position = position WHERE name = ?', [$projection::class]);
        $applied = $this->connection->fetchNumeric($this->lockingRead('SELECT position, applied_rows FROM '.ProjectionPosition::TABLE.' WHERE name = ?'), [$projection::class]);

        return false === $applied ? null : [$this->numberOf($applied[0] ?? null), $this->numberOf($applied[1] ?? null)];
    }

    // A locking read, because on an engine with snapshot reads a plain select inside a transaction can return the row as it was before another writer's commit; SQLite has one writer and takes no such clause.
    private function lockingRead(string $sql): string
    {
        return $this->connection->getDatabasePlatform() instanceof SQLitePlatform ? $sql : $sql.' FOR UPDATE';
    }

    // The inserted row is locked by its insert, so its position is known without reading it; SQLite's write lock, held since the update above, keeps another writer from adding it first.
    /**
     * @return array{int, int}
     */
    private function addedPositionOf(LedgerProjection $projection): array
    {
        $this->connection->insert(ProjectionPosition::TABLE, new ProjectionPosition($projection::class, 0, 0)->row());

        return [0, 0];
    }

    // A row stored below the applied ones was committed after a later one, or the ledger lost rows, so the state is built again from the first row instead of applying it out of order. The count tells it also when the late row is not the newest of its kind.
    /**
     * @param array{int, int} $applied
     */
    private function needsAllRows(LedgerProjection $projection, array $applied, int $stored): bool
    {
        [$position, $rows] = $applied;

        return 0 === $position || $position > $stored || $this->rowsUpTo($projection, $position) !== $rows;
    }

    // Counted on every append, because only the count tells a late row below the applied position; the ledger's index on kind and position answers it from the index alone.
    private function rowsUpTo(LedgerProjection $projection, int $position): int
    {
        return $this->numberOf($this->connection->fetchOne('SELECT COUNT(*) FROM ledger_event WHERE kind = ? AND position <= ?', [$projection->kind()->value, $position]));
    }

    // Under the lock lockedAppliedOf() took, so it commits with the append that found the late row, and the next catchUp() outside a transaction builds the state again because no count equals it.
    private function markBehind(LedgerProjection $projection): void
    {
        $this->connection->update(ProjectionPosition::TABLE, ['applied_rows' => ProjectionPosition::BEHIND], ['name' => $projection::class]);
    }

    /**
     * @return array{int, int}
     */
    private function forgotten(LedgerProjection $projection): array
    {
        $projection->forget();

        return [0, 0];
    }

    /**
     * @param array{int, int} $applied
     */
    private function applyAfter(LedgerProjection $projection, array $applied): void
    {
        [$position, $rows] = $applied;

        foreach ($this->rowsAfter($projection, $position) as [$at, $recorded]) {
            $projection->apply($recorded, $at);
            [$position, $rows] = [$at, $rows + 1];
        }

        $this->connection->update(ProjectionPosition::TABLE, ['position' => $position, 'applied_rows' => $rows], ['name' => $projection::class]);
    }

    /**
     * @return list<array{int, RecordedEvent}>
     */
    private function rowsAfter(LedgerProjection $projection, int $applied): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT position, id, payload, recorded_at, subject FROM ledger_event WHERE kind = ? AND position > ? ORDER BY position',
            [$projection->kind()->value, $applied],
        );

        return array_map(fn (array $row): array => $this->recordedOf($projection, $row), $rows);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{int, RecordedEvent}
     */
    private function recordedOf(LedgerProjection $projection, array $row): array
    {
        $id = $this->connection->convertToPHPValue($row['id'], UuidType::NAME);
        $recordedAt = $this->connection->convertToPHPValue($row['recorded_at'], self::RECORDED_AT_TYPE);
        $position = $row['position'];
        assert($id instanceof Uuid && $recordedAt instanceof DateTimeImmutable && is_string($row['payload']) && is_numeric($position));
        $subject = $row['subject'];

        return [(int) $position, new RecordedEvent($id, new LedgerEvent($projection->kind(), $row['payload'], is_string($subject) ? $subject : null), $recordedAt)];
    }

    // SQLite keeps a transaction open when it refuses its COMMIT as busy, while DBAL already counts it as ended (upstream/dbal-failed-commit-leaves-transaction-open): left open, it would hold the write lock for every later request on the connection, as in BuildSlots. It runs after any failed catch-up without an outer transaction, because a refused commit cannot be told from another failure. A failing rollback is not reported, so the caller gets the refused commit.
    private function rollBackWhatTheRefusedCommitLeftOpen(int $outer): void
    {
        if (0 !== $outer) {
            return;
        }

        $native = $this->connection->getNativeConnection();
        try {
            if ($native instanceof PDO && $native->inTransaction()) {
                $native->rollBack();
            }

            // SQLite3 cannot say whether a transaction is open, so the rollback is tried after every failed catch-up without an outer transaction.
            if ($native instanceof SQLite3) {
                $native->exec('ROLLBACK');
            }
        } catch (PDOException|SQLite3Exception) {
            return;
        }
    }

    private function numberOf(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
