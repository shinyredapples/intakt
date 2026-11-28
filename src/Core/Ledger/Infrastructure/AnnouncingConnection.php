<?php

declare(strict_types=1);

namespace Intakt\Core\Ledger\Infrastructure;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Exception;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Override;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Uid\Uuid;

// Sees only the outermost transaction: DBAL sends a nested one as savepoint statements, whose effect on the held events is read back from the ledger at commit instead of from their text.
#[Exclude]
final class AnnouncingConnection extends AbstractConnectionMiddleware
{
    // Below every supported engine's limit of bound values per statement.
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
    // Through the mapping's own type, so an id is compared in the form the ledger stored it (binary on SQLite, native on PostgreSQL).
    private function storedInLedgerOrder(array $ids): array
    {
        $type = new UuidType();
        $platform = $this->driver->getDatabasePlatform($this);
        $stored = [];

        foreach (array_chunk($ids, self::IDS_PER_READ) as $chunk) {
            $statement = $this->prepare('SELECT id, position FROM ledger_event WHERE id IN ('.implode(', ', array_fill(0, count($chunk), '?')).')');
            foreach ($chunk as $at => $id) {
                $statement->bindValue($at + 1, $type->convertToDatabaseValue($id, $platform), $type->getBindingType());
            }

            foreach ($statement->execute()->fetchAllAssociative() as $row) {
                $id = $type->convertToPHPValue($row['id'], $platform);
                if ($id instanceof Uuid) {
                    $stored[(int) $row['position']] = $id->toRfc4122();
                }
            }
        }

        ksort($stored);

        return array_values($stored);
    }
}
