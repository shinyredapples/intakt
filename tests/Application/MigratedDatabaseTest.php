<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\SQLitePlatform;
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

    public function testASecondUseGivesBackEveryRowTheMigrationsWroteAndNoOther(): void
    {
        MigratedDatabase::in(self::bootKernel());
        $written = $this->rows();
        $this->connection()->executeStatement('UPDATE ledger_projection SET position = 7');
        $this->connection()->executeStatement("INSERT INTO ledger_projection (name, position, applied_rows) VALUES ('left_behind', 1, 1)");
        self::assertNotEquals($written, $this->rows());

        self::ensureKernelShutdown();
        MigratedDatabase::in(self::bootKernel());

        self::assertNotSame([], $written['ledger_projection']);
        self::assertEquals($written, $this->rows());
    }

    public function testATableTheMappingDoesNotKnowIsAsTheMigrationsLeftItAfterATestChangedIt(): void
    {
        MigratedDatabase::in(self::bootKernel());
        $this->assertAServerKeepsTheTables(true);
        $this->connection()->executeStatement('ALTER TABLE reviewer_conversation ADD left_behind INTEGER');
        $this->assertAServerKeepsTheTables(false);

        self::ensureKernelShutdown();
        MigratedDatabase::in(self::bootKernel());

        $this->assertAServerKeepsTheTables(true);
        $this->expectException(DriverException::class);
        $this->connection()->fetchOne('SELECT left_behind FROM reviewer_conversation');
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

    // Only on a server, because SQLite gets a copy of the migrated file instead.
    private function assertAServerKeepsTheTables(bool $kept): void
    {
        if (!$this->connection()->getDatabasePlatform() instanceof SQLitePlatform) {
            self::assertSame($kept, new KeptMigrations($this->connection())->restored());
        }
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function rows(): array
    {
        $rows = [];
        foreach ($this->connection()->createSchemaManager()->introspectTableNames() as $table) {
            $name = $table->getUnqualifiedName()->getValue();
            $rows[$name] = $this->connection()->fetchAllAssociative(sprintf('SELECT * FROM %s ORDER BY 1', $this->connection()->getDatabasePlatform()->quoteSingleIdentifier($name)));
        }

        return $rows;
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
