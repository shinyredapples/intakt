<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use Closure;
use Doctrine\DBAL\Connection;

// Lets a test put a competing look's write right after a store's next statement, because only that order shows whether two statements of one write can be split.
final class InterleavedStatementConnection extends Connection
{
    // Runs once, after the next statement, so the competing look's own statement does not run it again.
    public ?Closure $afterStatement = null;

    public function executeStatement(string $sql, array $params = [], array $types = []): int|string
    {
        $affected = parent::executeStatement($sql, $params, $types);
        $afterStatement = $this->afterStatement;
        $this->afterStatement = null;
        $afterStatement?->__invoke();

        return $affected;
    }
}
