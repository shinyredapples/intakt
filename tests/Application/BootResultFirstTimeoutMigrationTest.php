<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use DoctrineMigrations\Version20261228100000;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;

// Covers nothing because the migrations bundle loads migrations by path, so their classes do not exist when PHPUnit reads the attributes.
#[Group('persistence')]
#[CoversNothing]
final class BootResultFirstTimeoutMigrationTest extends KernelTestCase
{
    // As the release before writes and reads a row, because a rollback swaps the image and keeps the database.
    private const string INSERT = "INSERT INTO watcher_boot_result (project, main_commit, tool_fingerprint, state, reason, alert_pending, download_refused, recorded_at, canary_claimed_at) VALUES ('alpha', '%s', 'tools-1', 'failed', 'no answer within 30 seconds: the server log is empty', 0, 0, '2026-12-28 10:00:00', NULL)";
    private const string SELECT = 'SELECT project, main_commit, tool_fingerprint, state, reason, alert_pending, download_refused, recorded_at, canary_claimed_at FROM watcher_boot_result';

    public function testTimeoutsOfTheReleaseBeforeStayDefiniteFailures(): void
    {
        $connection = $this->bootResultsOnSqlite();
        $connection->executeStatement(sprintf(self::INSERT, 'a'));

        $this->migrate($connection, 'up');
        $connection->executeStatement(sprintf(self::INSERT, 'b'));

        self::assertEquals([['state' => 'failed', 'first_timeout' => 0], ['state' => 'failed', 'first_timeout' => 0]], $connection->fetchAllAssociative('SELECT state, first_timeout FROM watcher_boot_result ORDER BY main_commit'));
    }

    public function testTheReleaseBeforeReadsAFirstTimeoutAsAFailureWithoutAnAlert(): void
    {
        $connection = $this->bootResultsOnSqlite();
        $this->migrate($connection, 'up');
        $connection->executeStatement(sprintf(self::INSERT, 'a'));
        $connection->executeStatement('UPDATE watcher_boot_result SET first_timeout = 1');

        self::assertEquals([$this->rowOfTheReleaseBefore()], $connection->fetchAllAssociative(self::SELECT));
    }

    public function testTheWayBackDropsTheMarkAndKeepsTheRow(): void
    {
        $connection = $this->bootResultsOnSqlite();
        $this->migrate($connection, 'up');
        $connection->executeStatement(sprintf(self::INSERT, 'a'));

        $this->migrate($connection, 'down');

        self::assertEquals([$this->rowOfTheReleaseBefore()], $connection->fetchAllAssociative('SELECT * FROM watcher_boot_result'));
    }

    private function bootResultsOnSqlite(): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE watcher_boot_result (project VARCHAR(255) NOT NULL, main_commit VARCHAR(64) NOT NULL, tool_fingerprint VARCHAR(255) NOT NULL, state VARCHAR(16) NOT NULL, reason CLOB NOT NULL, recorded_at DATETIME NOT NULL, alert_pending BOOLEAN DEFAULT 0 NOT NULL, canary_claimed_at DATETIME DEFAULT NULL, download_refused BOOLEAN DEFAULT 0 NOT NULL, PRIMARY KEY (project, main_commit, tool_fingerprint))');

        return $connection;
    }

    private function migrate(Connection $connection, string $direction): void
    {
        $migration = new Version20261228100000($connection, new NullLogger());
        $schema = $connection->createSchemaManager()->introspectSchema();
        'up' === $direction ? $migration->up($schema) : $migration->down($schema);

        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }
    }

    /**
     * @return array<string, int|string|null>
     */
    private function rowOfTheReleaseBefore(): array
    {
        return ['project' => 'alpha', 'main_commit' => 'a', 'tool_fingerprint' => 'tools-1', 'state' => 'failed', 'reason' => 'no answer within 30 seconds: the server log is empty', 'alert_pending' => 0, 'download_refused' => 0, 'recorded_at' => '2026-12-28 10:00:00', 'canary_claimed_at' => null];
    }
}
