<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\PDO\Exception;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Override;
use PDOException;

// A second connection to the test's database that answers as a locked one does, because a real lock would make each engine wait its own time before it gives up.
final class FailingAttemptConnection extends Connection
{
    // The column whose write is refused, so a test can choose the step the lock meets.
    public ?string $lockedColumn = null;

    public bool $refusesReadsAfterTheLock = false;

    private bool $refusesReads = false;

    #[Override]
    public function executeStatement(string $sql, array $params = [], array $types = []): int|string
    {
        if (null !== $this->lockedColumn && str_contains($sql, 'SET '.$this->lockedColumn)) {
            $this->refusesReads = $this->refusesReadsAfterTheLock;

            throw self::lock();
        }

        return parent::executeStatement($sql, $params, $types);
    }

    #[Override]
    public function fetchAllAssociative(string $query, array $params = [], array $types = []): array
    {
        if ($this->refusesReads) {
            throw self::lock();
        }

        return parent::fetchAllAssociative($query, $params, $types);
    }

    private static function lock(): LockWaitTimeoutException
    {
        return new LockWaitTimeoutException(Exception::new(new PDOException('database is locked')), null);
    }
}
