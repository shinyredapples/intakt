<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Doctrine\DBAL\DriverManager;
use Intakt\Plugin\GitHubForge\Domain\OpenFindingsWrite;
use Intakt\Plugin\GitHubForge\Infrastructure\StoredOpenFindingsWrites;

// The one table in memory, for forge tests that run without the install's database.
final readonly class OpenFindingsWriteTable
{
    public static function inMemory(): StoredOpenFindingsWrites
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement(sprintf('CREATE TABLE %s (token VARCHAR(128) NOT NULL, description_before CLOB NOT NULL, written_digest VARCHAR(64) NOT NULL, PRIMARY KEY (token))', OpenFindingsWrite::TABLE));

        return new StoredOpenFindingsWrites($connection);
    }
}
