<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\Migrations\AbstractMigration;
use DoctrineMigrations\Version20261212110000;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

// Covers nothing because the migrations bundle loads migrations by path, so their classes do not exist when PHPUnit reads the attributes.
#[Group('persistence')]
#[CoversNothing]
final class ReviewRoundPublishedStatusMigrationTest extends TestCase
{
    public function testARoundPublishedBeforeTheMigrationHasNoPublishedStatus(): void
    {
        $connection = $this->roundsOnSqlite();
        $connection->executeStatement("INSERT INTO review_round (id, state, published_at) VALUES ('0196a0a8-0000-7000-8000-000000000001', 'judged', '2026-12-11 10:00:00')");

        $this->migrate($connection, 'up');

        self::assertSame([null], $connection->fetchFirstColumn('SELECT published_status FROM review_round'));
    }

    // A rollback swaps the image and keeps the database, so the release before this one must still store its rounds on the new schema.
    public function testTheReleaseBeforeStoresARoundWithoutThePublishedStatusColumn(): void
    {
        $connection = $this->roundsOnSqlite();
        $this->migrate($connection, 'up');

        $connection->executeStatement("INSERT INTO review_round (id, state, published_at) VALUES ('0196a0a8-0000-7000-8000-000000000002', 'judged', '2026-12-12 10:00:00')");

        self::assertSame([null], $connection->fetchFirstColumn('SELECT published_status FROM review_round'));
    }

    // Checked on the columns, because the reader tells a status that no longer holds only by published_at no longer holding the marker.
    public function testTheReleaseBeforePublishesAKeptRoundAgainWithoutTouchingTheStatusTime(): void
    {
        $connection = $this->roundsOnSqlite();
        $this->migrate($connection, 'up');
        $connection->executeStatement("INSERT INTO review_round (id, state, published_at, published_status, published_status_at) VALUES ('0196a0a8-0000-7000-8000-000000000004', 'judged', '1970-01-01 00:00:00', 'success', '2026-12-12 10:00:00')");

        $connection->executeStatement("UPDATE review_round SET published_at = '2026-12-12 11:00:00'");

        self::assertSame([['published_at' => '2026-12-12 11:00:00', 'published_status_at' => '2026-12-12 10:00:00']], $connection->fetchAllAssociative('SELECT published_at, published_status_at FROM review_round'));
    }

    public function testTheWayBackDropsThePublishedStatusColumnAndKeepsTheRounds(): void
    {
        $connection = $this->roundsOnSqlite();
        $this->migrate($connection, 'up');
        $connection->executeStatement("INSERT INTO review_round (id, state, published_at, published_status) VALUES ('0196a0a8-0000-7000-8000-000000000003', 'judged', '2026-12-12 10:00:00', 'success')");

        $this->migrate($connection, 'down');

        $columns = $connection->createSchemaManager()->introspectTableColumnsByUnquotedName('review_round');
        self::assertArrayNotHasKey('published_status', $columns);
        self::assertArrayNotHasKey('published_status_at', $columns);
        self::assertSame(['2026-12-12 10:00:00'], $connection->fetchFirstColumn('SELECT published_at FROM review_round'));
    }

    // The release before reads published_at as the publication time, so the marker must not outlive the status time that stood in for it.
    public function testTheWayBackGivesAKeptPublicationItsRealTimeAgain(): void
    {
        $connection = $this->roundsOnSqlite();
        $this->migrate($connection, 'up');
        $connection->executeStatement("INSERT INTO review_round (id, state, published_at, published_status, published_status_at) VALUES ('0196a0a8-0000-7000-8000-000000000005', 'judged', '1970-01-01 00:00:00', 'pending', '2026-12-12 10:00:00')");
        $connection->executeStatement("INSERT INTO review_round (id, state, published_at, published_status, published_status_at) VALUES ('0196a0a8-0000-7000-8000-000000000006', 'judged', '2026-12-12 11:00:00', 'success', '2026-12-12 09:00:00')");

        $this->migrate($connection, 'down');

        self::assertSame(['2026-12-12 10:00:00', '2026-12-12 11:00:00'], $connection->fetchFirstColumn('SELECT published_at FROM review_round ORDER BY id'));
    }

    private function roundsOnSqlite(): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE review_round (id CHAR(36) NOT NULL, state VARCHAR(16) NOT NULL, published_at DATETIME DEFAULT NULL, PRIMARY KEY (id))');

        return $connection;
    }

    private function migrate(Connection $connection, string $direction): void
    {
        $migration = new Version20261212110000($connection, new NullLogger());
        $schema = $connection->createSchemaManager()->introspectSchema();
        'up' === $direction ? $migration->up($schema) : $migration->down($schema);
        $this->execute($migration, $connection);
    }

    private function execute(AbstractMigration $migration, Connection $connection): void
    {
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }
    }
}
