<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\HandBack\Infrastructure;

use Closure;
use Doctrine\DBAL\Connection;
use Override;

// Runs another writer right before the next write, because a race between a carry and a direct check must be forced into its failing order and not waited for.
final class WriteInterleavingConnection extends Connection
{
    public ?Closure $beforeNextWrite = null;

    #[Override]
    public function executeStatement(string $sql, array $params = [], array $types = []): int|string
    {
        $beforeNextWrite = $this->beforeNextWrite;
        $this->beforeNextWrite = null;

        if ($beforeNextWrite instanceof Closure) {
            $beforeNextWrite();
        }

        return parent::executeStatement($sql, $params, $types);
    }
}
