<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Doctrine\DBAL\Connection;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;

#[Group('persistence')]
#[CoversNothing]
final class MigratedDatabaseTest extends KernelTestCase
{
    public function testASecondUseGivesTheTablesOfTheMigrationsWithoutWhatWasLeftInBetween(): void
    {
        MigratedDatabase::in(self::bootKernel());
        $connection = $this->connection();
        $versions = $connection->fetchFirstColumn('SELECT version FROM doctrine_migration_versions ORDER BY version');
        $connection->executeStatement('CREATE TABLE left_behind (id INTEGER PRIMARY KEY)');
        $connection->executeStatement('DELETE FROM doctrine_migration_versions');
        self::assertTrue($connection->createSchemaManager()->tablesExist(['left_behind']));

        // On a new kernel, as the next test has one, because on a server the migrations' services remember that their table exists.
        self::ensureKernelShutdown();
        MigratedDatabase::in(self::bootKernel());
        $connection = $this->connection();

        self::assertNotSame([], $versions);
        self::assertSame($versions, $connection->fetchFirstColumn('SELECT version FROM doctrine_migration_versions ORDER BY version'));
        self::assertFalse($connection->createSchemaManager()->tablesExist(['left_behind']));
    }

    public function testADatabaseInMemoryKeepsTheTablesOfTheMigrations(): void
    {
        $url = $_ENV['DATABASE_URL'] ?? null;
        $_ENV['DATABASE_URL'] = 'sqlite:///:memory:';

        try {
            MigratedDatabase::in(self::bootKernel());

            self::assertNotSame([], $this->connection()->fetchFirstColumn('SELECT version FROM doctrine_migration_versions'));
        } finally {
            self::ensureKernelShutdown();
            if (null === $url) {
                unset($_ENV['DATABASE_URL']);
            } else {
                $_ENV['DATABASE_URL'] = $url;
            }
        }
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
