<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\Infrastructure;

use Doctrine\DBAL\Connection;

final readonly class AsyncQueue
{
    public function __construct(public Connection $connection, public string $table, public string $name)
    {
    }
}
