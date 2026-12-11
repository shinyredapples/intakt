<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;

final class SqliteWriteLock
{
    // An empty write as the transaction's first statement, because SQLite lets a transaction wait out another writer through its busy timeout only before it has read: one that read first and then writes while another connection writes is refused at once with "database is locked". A no-op inside a savepoint whose transaction already holds the lock, and on other engines.
    public static function takeFirst(Connection $connection, string $table, string $column): void
    {
        if ($connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $connection->executeStatement(sprintf('UPDATE %1$s SET %2$s = %2$s WHERE 1 = 0', $table, $column));
        }
    }
}
