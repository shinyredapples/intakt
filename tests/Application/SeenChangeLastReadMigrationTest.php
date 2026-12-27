<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use DoctrineMigrations\Version20261227090000;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;

// Covers nothing because the migrations bundle loads migrations by path, so their classes do not exist when PHPUnit reads the attributes.
#[Group('persistence')]
#[CoversNothing]
final class SeenChangeLastReadMigrationTest extends KernelTestCase
{
    private const string INSERT = "INSERT INTO watcher_seen_change (project, change_ref, head, updated_at) VALUES ('alpha', '%s', 'abc', '2026-12-22 10:00:00.000000')";

    // A rollback swaps the image and keeps the database, so the release before must still store its listings on the new schema.
    public function testRowsOfTheReleaseBeforeCountAsNeverRead(): void
    {
        $connection = $this->seenChangesOnSqlite();
        $connection->executeStatement(sprintf(self::INSERT, '7'));

        $this->migrate($connection, 'up');
        $connection->executeStatement(sprintf(self::INSERT, '8'));

        self::assertSame([['head' => 'abc', 'listed_at' => null, 'owner_read_updated_at' => null], ['head' => 'abc', 'listed_at' => null, 'owner_read_updated_at' => null]], $connection->fetchAllAssociative('SELECT head, listed_at, owner_read_updated_at FROM watcher_seen_change ORDER BY change_ref'));
    }

    public function testTheWayBackDropsTheReadTimesAndKeepsTheRow(): void
    {
        $connection = $this->seenChangesOnSqlite();
        $this->migrate($connection, 'up');
        $connection->executeStatement(sprintf(self::INSERT, '7'));

        $this->migrate($connection, 'down');

        self::assertSame([['project' => 'alpha', 'change_ref' => '7', 'head' => 'abc', 'updated_at' => '2026-12-22 10:00:00.000000']], $connection->fetchAllAssociative('SELECT * FROM watcher_seen_change'));
    }

    private function seenChangesOnSqlite(): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE watcher_seen_change (project VARCHAR(255) NOT NULL, change_ref VARCHAR(255) NOT NULL, head VARCHAR(64) NOT NULL, updated_at VARCHAR(26) NOT NULL, PRIMARY KEY (project, change_ref))');

        return $connection;
    }

    private function migrate(Connection $connection, string $direction): void
    {
        $migration = new Version20261227090000($connection, new NullLogger());
        $schema = $connection->createSchemaManager()->introspectSchema();
        'up' === $direction ? $migration->up($schema) : $migration->down($schema);

        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }
    }
}
