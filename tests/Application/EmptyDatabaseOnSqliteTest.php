<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;

// Not in the persistence group, because MySQL, MariaDB and PostgreSQL never take the SQLite path these cases prove.
#[CoversNothing]
final class EmptyDatabaseOnSqliteTest extends KernelTestCase
{
    public function testAResetWhoseDeleteFailsStillRestoresForeignKeyEnforcement(): void
    {
        EmptyDatabase::rowsIn(self::getContainer());
        $connection = $this->connection();
        $connection->executeStatement('PRAGMA foreign_keys = ON');
        $connection->executeStatement('PRAGMA busy_timeout = 0');
        $writer = DriverManager::getConnection($connection->getParams());
        $writer->executeStatement('BEGIN IMMEDIATE');

        try {
            EmptyDatabase::rowsIn(self::getContainer());
            self::fail('The other connection holds the write lock.');
        } catch (Exception $error) {
            self::assertStringContainsString('database is locked', $error->getMessage());
        } finally {
            $writer->executeStatement('ROLLBACK');
            $writer->close();
        }

        self::assertEquals(1, $connection->fetchOne('PRAGMA foreign_keys'));
    }

    public function testAFileWhoseFingerprintAnOlderMappingWroteIsRebuiltToTheCurrentMapping(): void
    {
        EmptyDatabase::rowsIn(self::getContainer());
        $connection = $this->connection();
        $connection->executeStatement('ALTER TABLE watcher_boot_result DROP COLUMN alert_pending');
        $definitions = $connection->fetchAllNumeric(
            "SELECT type, name, sql FROM sqlite_master WHERE type IN ('table', 'index') AND tbl_name NOT IN (?) ORDER BY type, name",
            [['sqlite_sequence', ...EmptyDatabase::UNMAPPED_TABLES]],
            [ArrayParameterType::STRING],
        );
        $connection->executeStatement(sprintf('PRAGMA user_version = %d', max(1, crc32(json_encode($definitions, JSON_THROW_ON_ERROR)) & 0x7FFFFFFF)));

        EmptyDatabase::rowsIn(self::getContainer());

        self::assertContains('alert_pending', $connection->fetchFirstColumn("SELECT name FROM pragma_table_info('watcher_boot_result')"));
    }

    public function testAResetDropsATriggerWithAQuoteInItsName(): void
    {
        EmptyDatabase::rowsIn(self::getContainer());
        $this->connection()->executeStatement('CREATE TRIGGER "keep""rows" BEFORE DELETE ON budget_account_cooldown BEGIN SELECT RAISE(ABORT, \'kept\'); END');

        EmptyDatabase::rowsIn(self::getContainer());

        self::assertEquals(0, $this->connection()->fetchOne("SELECT COUNT(*) FROM sqlite_master WHERE type = 'trigger'"));
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
