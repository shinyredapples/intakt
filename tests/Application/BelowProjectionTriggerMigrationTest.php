<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use DoctrineMigrations\Version20261216100000;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

// Covers nothing because the migrations bundle loads migrations by path, so their classes do not exist when PHPUnit reads the attributes.
#[Group('persistence')]
#[CoversNothing]
final class BelowProjectionTriggerMigrationTest extends TestCase
{
    public function testARowStoredBelowAKeptStateLeavesOnlyThatStateBehind(): void
    {
        $connection = $this->ledgerOnSqlite();
        $this->migrate($connection, 'up');

        $connection->insert('ledger_event', ['position' => 3, 'kind' => 'build_step_ended']);

        self::assertEquals([['above', 5, -1], ['below', 2, 2], ['unapplied', 0, 0]], $this->positions($connection));
    }

    public function testARowStoredAboveEveryKeptStateLeavesThemAsTheyWere(): void
    {
        $connection = $this->ledgerOnSqlite();
        $this->migrate($connection, 'up');

        $connection->insert('ledger_event', ['position' => 6, 'kind' => 'build_step_ended']);

        self::assertEquals([['above', 5, 4], ['below', 2, 2], ['unapplied', 0, 0]], $this->positions($connection));
    }

    public function testTheWayBackRemovesTheTrigger(): void
    {
        $connection = $this->ledgerOnSqlite();
        $this->migrate($connection, 'up');

        $this->migrate($connection, 'down');
        $connection->insert('ledger_event', ['position' => 3, 'kind' => 'build_step_ended']);

        self::assertEquals([['above', 5, 4], ['below', 2, 2], ['unapplied', 0, 0]], $this->positions($connection));
    }

    private function ledgerOnSqlite(): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE ledger_event (position INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, kind VARCHAR(64) NOT NULL)');
        $connection->executeStatement('CREATE TABLE ledger_projection (name VARCHAR(255) NOT NULL, position BIGINT NOT NULL, applied_rows BIGINT NOT NULL, PRIMARY KEY (name))');

        foreach ([['above', 5, 4], ['below', 2, 2], ['unapplied', 0, 0]] as [$name, $position, $rows]) {
            $connection->insert('ledger_projection', ['name' => $name, 'position' => $position, 'applied_rows' => $rows]);
        }

        return $connection;
    }

    private function migrate(Connection $connection, string $direction): void
    {
        $migration = new Version20261216100000($connection, new NullLogger());
        $schema = $connection->createSchemaManager()->introspectSchema();
        'up' === $direction ? $migration->up($schema) : $migration->down($schema);

        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }
    }

    /**
     * @return list<list<mixed>>
     */
    private function positions(Connection $connection): array
    {
        return $connection->fetchAllNumeric('SELECT name, position, applied_rows FROM ledger_projection ORDER BY name');
    }
}
