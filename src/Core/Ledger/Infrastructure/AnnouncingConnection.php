<?php

declare(strict_types=1);

namespace Intakt\Core\Ledger\Infrastructure;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Exception;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Override;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Uid\Uuid;

// The held events are checked against the ledger at commit, because DBAL sends a nested transaction as savepoint statements, which this connection does not read: the database's own result is the only one that holds for every way such a statement can be written, prepared or run.
#[Exclude]
final class AnnouncingConnection extends AbstractConnectionMiddleware
{
    // Read in parts, because each engine limits the values bound to one statement.
    private const int IDS_PER_READ = 500;

    public function __construct(
        Connection $connection,
        private readonly Driver $driver,
        private readonly LedgerAnnouncements $announcements,
    ) {
        parent::__construct($connection);
    }

    #[Override]
    public function beginTransaction(): void
    {
        parent::beginTransaction();
        $this->announcements->transactionBegan();
    }

    // The listeners run after the driver's commit, while DBAL still counts the transaction as open: one that opened a transaction would get a savepoint, and one that threw would report a stored commit as failed. The History push catches its own failures and opens none.
    #[Override]
    public function commit(): void
    {
        $this->announcements->keepOnlyStored($this->storedInLedgerOrder(...));

        try {
            parent::commit();
        } catch (Exception $failure) {
            // Dropped, because a commit that failed stored none of the held events.
            $this->announcements->rolledBack();

            throw $failure;
        }

        $this->announcements->committed();
    }

    #[Override]
    public function rollBack(): void
    {
        $this->announcements->rolledBack();
        parent::rollBack();
    }

    /**
     * @param list<Uuid> $ids
     *
     * @return list<string>
     */
    private function storedInLedgerOrder(array $ids): array
    {
        $platform = $this->driver->getDatabasePlatform($this);
        $stored = [];

        foreach (array_chunk($ids, self::IDS_PER_READ) as $chunk) {
            $stored += $this->storedOf($chunk, $platform);
        }

        ksort($stored);

        return array_values($stored);
    }

    /**
     * @param list<Uuid> $ids
     *
     * @return array<int, string>
     */
    // Through the mapping's own type, so an id is compared in the form the ledger stored it (binary on SQLite, native on PostgreSQL); keyed by position, because that is the ledger's order.
    private function storedOf(array $ids, AbstractPlatform $platform): array
    {
        $type = new UuidType();
        $statement = $this->prepare('SELECT id, position FROM ledger_event WHERE id IN ('.implode(', ', array_fill(0, count($ids), '?')).')');
        foreach ($ids as $at => $id) {
            $statement->bindValue($at + 1, $type->convertToDatabaseValue($id, $platform), $type->getBindingType());
        }

        $stored = [];
        foreach ($statement->execute()->fetchAllAssociative() as $row) {
            $id = $type->convertToPHPValue($row['id'], $platform);
            $position = $row['position'];
            if ($id instanceof Uuid && is_numeric($position)) {
                $stored[(int) $position] = $id->toRfc4122();
            }
        }

        return $stored;
    }
}
