<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use DoctrineMigrations\Version20261028120000;
use DoctrineMigrations\Version20261122110000;
use DoctrineMigrations\Version20261206100000;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

// Covers nothing because the migrations bundle loads migrations by path, so their classes do not exist when PHPUnit reads the attributes.
#[Group('persistence')]
#[CoversNothing]
final class LedgerKindPositionMigrationTest extends TestCase
{
    private const array TRIGGERS = ['ledger_event_no_delete', 'ledger_event_no_replace', 'ledger_event_no_update'];

    public function testTheIndexIsAddedAndTheAppendOnlyTriggersStay(): void
    {
        $connection = $this->ledgerOnSqlite();

        $this->migrate(new Version20261206100000($connection, new NullLogger()), $connection, up: true);

        self::assertContains('ledger_event_kind_position', $this->indexesOf($connection));
        self::assertSame(self::TRIGGERS, $this->triggersOf($connection));
    }

    public function testTheWayBackDropsTheIndexAndKeepsTheAppendOnlyTriggers(): void
    {
        $connection = $this->ledgerOnSqlite();
        $this->migrate(new Version20261206100000($connection, new NullLogger()), $connection, up: true);

        $this->migrate(new Version20261206100000($connection, new NullLogger()), $connection, up: false);

        self::assertNotContains('ledger_event_kind_position', $this->indexesOf($connection));
        self::assertSame(self::TRIGGERS, $this->triggersOf($connection));
    }

    public function testTheWayBackOnMysqlNamesTheTableOfTheIndexItDrops(): void
    {
        $migration = new Version20261206100000(DriverManager::getConnection(['driver' => 'pdo_mysql', 'serverVersion' => '8.4.0']), new NullLogger());

        $migration->down(new Schema());

        self::assertSame('DROP INDEX ledger_event_kind_position ON ledger_event', $migration->getSql()[0]->getStatement());
    }

    private function ledgerOnSqlite(): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE ledger_event (position INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, id CHAR(36) NOT NULL, kind VARCHAR(32) NOT NULL, payload CLOB NOT NULL, recorded_at DATETIME NOT NULL)');
        $this->migrate(new Version20261028120000($connection, new NullLogger()), $connection, up: true);
        $this->migrate(new Version20261122110000($connection, new NullLogger()), $connection, up: true);

        return $connection;
    }

    private function migrate(AbstractMigration $migration, Connection $connection, bool $up): void
    {
        $up ? $migration->up(new Schema()) : $migration->down(new Schema());

        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }
    }

    /**
     * @return list<mixed>
     */
    private function indexesOf(Connection $connection): array
    {
        return $connection->fetchFirstColumn("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'ledger_event'");
    }

    /**
     * @return list<mixed>
     */
    private function triggersOf(Connection $connection): array
    {
        return $connection->fetchFirstColumn("SELECT name FROM sqlite_master WHERE type = 'trigger' AND tbl_name = 'ledger_event' ORDER BY name");
    }
}
