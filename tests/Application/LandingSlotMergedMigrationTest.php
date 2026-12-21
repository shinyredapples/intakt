<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Name\OptionallyQualifiedName;
use DoctrineMigrations\Version20261221110000;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

// Covers nothing because the migrations bundle loads migrations by path, so their classes do not exist when PHPUnit reads the attributes.
#[Group('persistence')]
#[CoversNothing]
final class LandingSlotMergedMigrationTest extends TestCase
{
    public function testASlotHeldBeforeTheMigrationKeepsItsHolderAndHasNoPreparedMerge(): void
    {
        $connection = $this->slotsOnSqlite();
        $connection->executeStatement("INSERT INTO landing_slot (project, change_id, head, turn) VALUES ('alpha', 7, 'abc123', 3)");

        $this->migrate($connection, 'up');

        self::assertSame([['change_id' => 7, 'head' => 'abc123', 'turn' => 3, 'merged' => null]], $connection->fetchAllAssociative('SELECT change_id, head, turn, merged FROM landing_slot'));
    }

    // A rollback swaps the image and keeps the database, so the release before must still store its slots on the new schema.
    public function testTheReleaseBeforeStoresASlotWithoutThePreparedMerge(): void
    {
        $connection = $this->slotsOnSqlite();
        $this->migrate($connection, 'up');

        $connection->executeStatement("INSERT INTO landing_slot (project, change_id, head, turn) VALUES ('beta', 8, 'def456', 1)");

        self::assertSame([null], $connection->fetchFirstColumn('SELECT merged FROM landing_slot'));
    }

    public function testTheWayBackDropsThePreparedMergeAndKeepsTheHolder(): void
    {
        $connection = $this->slotsOnSqlite();
        $this->migrate($connection, 'up');
        $connection->executeStatement("INSERT INTO landing_slot (project, change_id, head, turn, merged) VALUES ('alpha', 7, 'abc123', 3, 'fed987')");

        $this->migrate($connection, 'down');

        $columns = array_map(static fn (Column $column): string => $column->getObjectName()->getIdentifier()->getValue(), $connection->createSchemaManager()->introspectTableColumns(OptionallyQualifiedName::unquoted('landing_slot')));
        self::assertSame([['project', 'change_id', 'head', 'turn'], ['abc123']], [$columns, $connection->fetchFirstColumn('SELECT head FROM landing_slot')]);
    }

    private function slotsOnSqlite(): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE landing_slot (project VARCHAR(64) NOT NULL, change_id INTEGER DEFAULT NULL, head VARCHAR(64) DEFAULT NULL, turn INTEGER DEFAULT 0 NOT NULL, PRIMARY KEY (project))');

        return $connection;
    }

    private function migrate(Connection $connection, string $direction): void
    {
        $migration = new Version20261221110000($connection, new NullLogger());
        $schema = $connection->createSchemaManager()->introspectSchema();
        'up' === $direction ? $migration->up($schema) : $migration->down($schema);

        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }
    }
}
