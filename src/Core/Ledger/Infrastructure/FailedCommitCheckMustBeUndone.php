<?php

declare(strict_types=1);

namespace Intakt\Core\Ledger\Infrastructure;

use RuntimeException;
use Throwable;

// Exists because a database that aborts a transaction on a failed statement turns its commit into a rollback, so a commit after a check that could not be undone would report success for writes that are gone.
final class FailedCommitCheckMustBeUndone extends RuntimeException
{
    public static function butTheRollbackToItsSavepointFailed(string $savepoint, Throwable $failure): self
    {
        return new self("The ledger's commit check failed and the rollback to its savepoint {$savepoint} failed too, so the transaction is rolled back instead of committed: {$failure->getMessage()}", 0, $failure);
    }
}
