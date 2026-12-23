<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use DoctrineMigrations\Version20261222180000;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;

// Covers nothing because the migrations bundle loads migrations by path, so their classes do not exist when PHPUnit reads the attributes.
#[Group('persistence')]
#[CoversNothing]
final class LandingSlotMergeShownMigrationTest extends KernelTestCase
{
    // A rollback swaps the image and keeps the database, so the release before must still store its slots on the new schema.
    public function testASlotOfTheReleaseBeforeKeepsItsMergeAndHasNoShownTimeOrContent(): void
    {
        $connection = $this->slotsOnSqlite();
        $connection->executeStatement("INSERT INTO landing_slot (project, change_id, merged, turn) VALUES ('alpha', 7, 'fed987', 3)");

        $this->migrate($connection, 'up');
        $connection->executeStatement("INSERT INTO landing_slot (project, change_id, merged, turn) VALUES ('beta', 8, 'def456', 1)");

        self::assertSame([['merged' => 'fed987', 'merge_shown_at' => null, 'content_before_push' => null], ['merged' => 'def456', 'merge_shown_at' => null, 'content_before_push' => null]], $connection->fetchAllAssociative('SELECT merged, merge_shown_at, content_before_push FROM landing_slot ORDER BY project'));
    }

    public function testTheWayBackDropsTheShownTimeAndTheContentAndKeepsTheMerge(): void
    {
        $connection = $this->slotsOnSqlite();
        $this->migrate($connection, 'up');
        $connection->executeStatement("INSERT INTO landing_slot (project, change_id, merged, turn, merge_shown_at, content_before_push) VALUES ('alpha', 7, 'fed987', 3, '2026-12-22 10:00:00', 'abc123')");

        $this->migrate($connection, 'down');

        self::assertSame([['project' => 'alpha', 'change_id' => 7, 'merged' => 'fed987', 'turn' => 3]], $connection->fetchAllAssociative('SELECT * FROM landing_slot'));
    }

    private function slotsOnSqlite(): Connection
    {
        // Read once, because the kernel's connection registers the column type the migration names.
        self::getContainer()->get('doctrine.dbal.default_connection');
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE landing_slot (project VARCHAR(64) NOT NULL, change_id INTEGER DEFAULT NULL, merged VARCHAR(64) DEFAULT NULL, turn INTEGER DEFAULT 0 NOT NULL, PRIMARY KEY (project))');

        return $connection;
    }

    private function migrate(Connection $connection, string $direction): void
    {
        $migration = new Version20261222180000($connection, new NullLogger());
        $schema = $connection->createSchemaManager()->introspectSchema();
        'up' === $direction ? $migration->up($schema) : $migration->down($schema);

        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }
    }
}
