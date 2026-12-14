<?php

declare(strict_types=1);

namespace Intakt\Core\Ledger\Infrastructure;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerProjection;
use Intakt\Core\Ledger\Contract\LedgerProjections;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Domain\ProjectionPosition;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Uid\Uuid;

// Through the connection, because the rows are applied inside the flush that stores a ledger row, where the entity manager takes no new queries or work.
#[AsAlias(LedgerProjections::class)]
final readonly class DoctrineLedgerProjections implements LedgerProjections
{
    private const string RECORDED_AT_TYPE = 'utc_datetime_immutable';

    public function __construct(private Connection $connection)
    {
    }

    public function catchUp(LedgerProjection $projection): void
    {
        if ($this->newestPositionOf($projection) === $this->appliedPositionOf($projection)) {
            return;
        }

        $this->connection->transactional(function () use ($projection): void {
            $applied = $this->lockedPositionOf($projection);
            $this->applyAfter($projection, $applied, $this->newestPositionOf($projection));
        });
    }

    // Inside the transaction that stored the row at the given position, so the projection's state commits or rolls back with it.
    public function catchUpWith(LedgerProjection $projection, int $stored): void
    {
        $this->applyAfter($projection, $this->lockedPositionOf($projection), $stored);
    }

    private function newestPositionOf(LedgerProjection $projection): int
    {
        $newest = $this->connection->fetchOne('SELECT MAX(position) FROM ledger_event WHERE kind = ?', [$projection->kind()->value]);

        return is_numeric($newest) ? (int) $newest : 0;
    }

    private function appliedPositionOf(LedgerProjection $projection): int
    {
        $applied = $this->connection->fetchOne('SELECT position FROM '.ProjectionPosition::TABLE.' WHERE name = ?', [$projection::class]);

        return is_numeric($applied) ? (int) $applied : 0;
    }

    // Under the lock of the projection's position, so two writers never apply the same rows, and every row of the kind committed before the lock is read.
    private function lockedPositionOf(LedgerProjection $projection): int
    {
        // An update that changes nothing, because it takes the row's write lock on every engine, and on SQLite the database's write lock, which a select does not take.
        $this->connection->executeStatement('UPDATE '.ProjectionPosition::TABLE.' SET position = position WHERE name = ?', [$projection::class]);
        $position = $this->connection->fetchOne('SELECT position FROM '.ProjectionPosition::TABLE.' WHERE name = ?', [$projection::class]);

        if (is_numeric($position)) {
            return (int) $position;
        }

        $this->addPositionOf($projection);

        return $this->lockedPositionOf($projection);
    }

    private function addPositionOf(LedgerProjection $projection): void
    {
        try {
            // In a savepoint, because a refused insert must not abort the transaction that stores the ledger row.
            $this->connection->transactional(static fn (Connection $connection): int|string => $connection->insert(ProjectionPosition::TABLE, new ProjectionPosition($projection::class, 0)->row()));
        } catch (UniqueConstraintViolationException) {
            // Another writer added the row first, so locking it again finds it.
        }
    }

    // A row stored below the applied ones was committed after a later one, or the ledger lost rows, so the state is built again from the first row instead of applying it out of order.
    private function applyAfter(LedgerProjection $projection, int $applied, int $stored): void
    {
        if (0 === $applied || $applied > $stored) {
            $projection->forget();
            $applied = 0;
        }

        foreach ($this->rowsAfter($projection, $applied) as [$position, $recorded]) {
            $projection->apply($recorded, $position);
            $applied = $position;
        }

        $this->connection->update(ProjectionPosition::TABLE, ['position' => $applied], ['name' => $projection::class]);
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
}
