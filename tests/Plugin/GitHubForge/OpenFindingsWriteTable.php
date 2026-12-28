<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Doctrine\DBAL\DriverManager;
use Intakt\Plugin\GitHubForge\Domain\OpenFindingsWrite;
use Intakt\Plugin\GitHubForge\Infrastructure\StoredOpenFindingsWrites;
use Intakt\Plugin\GitHubForge\Infrastructure\VerdictLocks;
use Symfony\Component\Lock\LockFactory;

// In memory, because most forge tests run without the install's database.
final readonly class OpenFindingsWriteTable
{
    public static function inMemory(LockFactory $locks): StoredOpenFindingsWrites
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement(sprintf('CREATE TABLE %s (token VARCHAR(128) NOT NULL, description_before CLOB NOT NULL, written_digest VARCHAR(64) NOT NULL, PRIMARY KEY (token))', OpenFindingsWrite::TABLE));

        return new StoredOpenFindingsWrites($connection, new VerdictLocks($locks));
    }
}
