<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\UseCase\RecoverAsyncDeliveries;

use Doctrine\DBAL\Connection;

// Kept together, because the select and the guarded update must name the very table and queue the transport's DSN resolves to.
final readonly class AsyncQueue
{
    public function __construct(
        public Connection $connection,
        public string $table,
        public string $name,
    ) {
    }
}
