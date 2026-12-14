<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\UseCase\RecoverAsyncDeliveries;

use Doctrine\DBAL\Connection;

// The table and queue name the async transport's DSN resolves to, with the connection that holds them.
final readonly class AsyncQueue
{
    public function __construct(
        public Connection $connection,
        public string $table,
        public string $name,
    ) {
    }
}
