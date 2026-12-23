<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Name\OptionallyQualifiedName;
use DoctrineMigrations\Version20261221120000;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

// Covers nothing because the migrations bundle loads migrations by path, so their classes do not exist when PHPUnit reads the attributes.
#[Group('persistence')]
#[CoversNothing]
final class SeenChangeGreenSinceMigrationTest extends TestCase
{
    public function testAHeadListedBeforeTheMigrationKeepsItsRowAndHasNoGreenMoment(): void
    {
        $connection = $this->listingOnSqlite();
        $this->list($connection, '7');

        $this->migrate($connection, 'up');

        self::assertSame([['change_ref' => '7', 'head' => 'abc123', 'green_since' => null, 'green_head' => null]], $connection->fetchAllAssociative('SELECT change_ref, head, green_since, green_head FROM watcher_seen_change'));
    }

    // A rollback swaps the image and keeps the database, so the release before must still store its listing on the new schema.
    public function testTheReleaseBeforeStoresAListedHeadWithoutAGreenMoment(): void
    {
        $connection = $this->listingOnSqlite();
        $this->migrate($connection, 'up');

        $this->list($connection, '8');

        self::assertSame([['change_ref' => '8', 'green_since' => null, 'green_head' => null]], $connection->fetchAllAssociative('SELECT change_ref, green_since, green_head FROM watcher_seen_change'));
    }

    public function testTheWayBackDropsTheGreenMomentAndKeepsTheListedHead(): void
    {
        $connection = $this->listingOnSqlite();
        $this->migrate($connection, 'up');
        $this->list($connection, '7');
        $connection->executeStatement("UPDATE watcher_seen_change SET green_since = '2026-11-02 10:00:00.000000', green_head = head");

        $this->migrate($connection, 'down');

        $columns = array_map(static fn (Column $column): string => $column->getObjectName()->getIdentifier()->getValue(), $connection->createSchemaManager()->introspectTableColumns(OptionallyQualifiedName::unquoted('watcher_seen_change')));
        self::assertSame([['project', 'change_ref', 'head', 'updated_at', 'queued_head'], ['abc123']], [$columns, $connection->fetchFirstColumn('SELECT head FROM watcher_seen_change')]);
    }

    private function listingOnSqlite(): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE watcher_seen_change (project VARCHAR(255) NOT NULL, change_ref VARCHAR(255) NOT NULL, head VARCHAR(64) NOT NULL, updated_at VARCHAR(26) NOT NULL, queued_head VARCHAR(64) DEFAULT NULL, PRIMARY KEY (project, change_ref))');

        return $connection;
    }

    private function list(Connection $connection, string $change): void
    {
        $connection->executeStatement("INSERT INTO watcher_seen_change (project, change_ref, head, updated_at) VALUES ('alpha', ?, 'abc123', '2026-11-02 09:00:00.000000')", [$change]);
    }

    private function migrate(Connection $connection, string $direction): void
    {
        $migration = new Version20261221120000($connection, new NullLogger());
        $schema = $connection->createSchemaManager()->introspectSchema();
        'up' === $direction ? $migration->up($schema) : $migration->down($schema);

        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }
    }
}
