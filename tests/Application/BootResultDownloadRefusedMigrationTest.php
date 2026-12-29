<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use DoctrineMigrations\Version20261225100000;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;

// Covers nothing because the migrations bundle loads migrations by path, so their classes do not exist when PHPUnit reads the attributes.
#[Group('persistence')]
#[CoversNothing]
final class BootResultDownloadRefusedMigrationTest extends KernelTestCase
{
    private const string INSERT = "INSERT INTO watcher_boot_result (project, main_commit, tool_fingerprint, state, reason, recorded_at, alert_pending) VALUES ('alpha', '%s', 'tools-1', 'failed', 'HTTP/2 429', '2026-12-25 10:00:00', 0)";

    // A rollback swaps the image and keeps the database, so the release before must still store its results on the new schema.
    public function testFailedRowsOfTheReleaseBeforeStayDefiniteFailures(): void
    {
        $connection = $this->bootResultsOnSqlite();
        $connection->executeStatement(sprintf(self::INSERT, 'a'));

        $this->migrate($connection, 'up');
        $connection->executeStatement(sprintf(self::INSERT, 'b'));

        self::assertEquals([['state' => 'failed', 'download_refused' => 0], ['state' => 'failed', 'download_refused' => 0]], $connection->fetchAllAssociative('SELECT state, download_refused FROM watcher_boot_result ORDER BY main_commit'));
    }

    public function testTheWayBackDropsTheMarkAndKeepsTheRow(): void
    {
        $connection = $this->bootResultsOnSqlite();
        $this->migrate($connection, 'up');
        $connection->executeStatement(sprintf(self::INSERT, 'a'));

        $this->migrate($connection, 'down');

        self::assertEquals([['project' => 'alpha', 'main_commit' => 'a', 'tool_fingerprint' => 'tools-1', 'state' => 'failed', 'reason' => 'HTTP/2 429', 'recorded_at' => '2026-12-25 10:00:00', 'alert_pending' => 0, 'canary_claimed_at' => null]], $connection->fetchAllAssociative('SELECT * FROM watcher_boot_result'));
    }

    private function bootResultsOnSqlite(): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE watcher_boot_result (project VARCHAR(255) NOT NULL, main_commit VARCHAR(64) NOT NULL, tool_fingerprint VARCHAR(255) NOT NULL, state VARCHAR(16) NOT NULL, reason CLOB NOT NULL, recorded_at DATETIME NOT NULL, alert_pending BOOLEAN DEFAULT 0 NOT NULL, canary_claimed_at DATETIME DEFAULT NULL, PRIMARY KEY (project, main_commit, tool_fingerprint))');

        return $connection;
    }

    private function migrate(Connection $connection, string $direction): void
    {
        $migration = new Version20261225100000($connection, new NullLogger());
        $schema = $connection->createSchemaManager()->introspectSchema();
        'up' === $direction ? $migration->up($schema) : $migration->down($schema);

        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }
    }
}
