<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Doctrine\DBAL\Connection;

// Runs one statement right after a row is first read, as another worker would between that read and the write that follows it.
final class StatementOnFirstLoad
{
    private bool $ran = false;

    /**
     * @param list<string> $parameters
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly string $statement,
        private readonly array $parameters = [],
    ) {
    }

    public function postLoad(): void
    {
        if ($this->ran) {
            return;
        }

        $this->ran = true;
        $this->connection->executeStatement($this->statement, $this->parameters);
    }
}
