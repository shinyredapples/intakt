<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\Contract;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use PDO;
use PDOException;
use SQLite3;
use SQLite3Exception;

final readonly class RefusedCommit
{
    // SQLite keeps a transaction open when it refuses its COMMIT as busy, while DBAL already counts it as ended (upstream/dbal-failed-commit-leaves-transaction-open): left open, it keeps the write lock from every other writer until the worker ends. Only for the outermost transaction ($outer is the nesting level before it began), because a caller's transaction is never ended here. A failing rollback or connection is not reported, so the caller rethrows its own failure.
    public static function rollBackWhatItLeftOpen(Connection $connection, int $outer): void
    {
        if (0 !== $outer) {
            return;
        }

        try {
            $native = $connection->getNativeConnection();

            if ($native instanceof PDO && $native->inTransaction()) {
                $native->rollBack();
            }

            // SQLite3 cannot say whether a transaction is open, so the rollback is tried after a failed outermost transaction only.
            if ($native instanceof SQLite3) {
                $native->exec('ROLLBACK');
            }
        } catch (PDOException|SQLite3Exception|Exception) {
            return;
        }
    }
}
