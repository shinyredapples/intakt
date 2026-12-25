<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use DoctrineMigrations\Version20261223120000;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;

// Covers nothing because the migrations bundle loads migrations by path, so their classes do not exist when PHPUnit reads the attributes.
#[Group('persistence')]
#[CoversNothing]
final class LandingAttemptMigrationTest extends KernelTestCase
{
    public function testTheWayUpCreatesAnEmptyTableOfAttemptsAndTheWayBackDropsIt(): void
    {
        // Read once, because the kernel's connection registers the column type the migration names.
        self::getContainer()->get('doctrine.dbal.default_connection');
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        $this->migrate($connection, 'up');
        self::assertSame(0, $connection->fetchOne('SELECT COUNT(*) FROM landing_attempt'));

        $this->migrate($connection, 'down');
        self::assertFalse($connection->createSchemaManager()->tableExists('landing_attempt'));
    }

    private function migrate(Connection $connection, string $direction): void
    {
        $migration = new Version20261223120000($connection, new NullLogger());
        $schema = $connection->createSchemaManager()->introspectSchema();
        'up' === $direction ? $migration->up($schema) : $migration->down($schema);

        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }
    }
}
