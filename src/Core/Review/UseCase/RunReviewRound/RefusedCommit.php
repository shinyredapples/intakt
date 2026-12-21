<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Doctrine\DBAL\Connection;
use PDO;
use PDOException;
use SQLite3;
use SQLite3Exception;

final readonly class RefusedCommit
{
    // Only for the outermost transaction, because a refused commit leaves the native transaction open while DBAL already counts none, and the open one keeps SQLite's lock from every other writer until the worker ends; a caller's transaction is never ended here.
    public static function rollBackWhatItLeftOpen(Connection $connection, int $outer): void
    {
        if (0 !== $outer) {
            return;
        }

        $native = $connection->getNativeConnection();

        try {
            if ($native instanceof PDO && $native->inTransaction()) {
                $native->rollBack();
            }

            // SQLite3 cannot say whether a transaction is open, so the rollback is tried after a failed outermost transaction only.
            if ($native instanceof SQLite3) {
                $native->exec('ROLLBACK');
            }
        } catch (PDOException|SQLite3Exception) {
            return;
        }
    }
}
