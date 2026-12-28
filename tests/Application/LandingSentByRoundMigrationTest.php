<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use DoctrineMigrations\Version20261227130000;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;

// Covers nothing because the migrations bundle loads migrations by path, so their classes do not exist when PHPUnit reads the attributes.
#[Group('persistence')]
#[CoversNothing]
final class LandingSentByRoundMigrationTest extends KernelTestCase
{
    // A rollback swaps the image and keeps the database, so the release before must still store its rows on the new schema.
    #[TestWith(['landing_head', 'sent_by_round_ready_at'])]
    #[TestWith(['landing_attempt', 'sent_by_round_turn'])]
    public function testARowOfTheReleaseBeforeStaysAndNamesNoRound(string $table, string $belongsTo): void
    {
        $connection = $this->landingsOnSqlite();
        $connection->executeStatement(sprintf("INSERT INTO %s (project, head) VALUES ('alpha', 'abc123')", $table));

        $this->migrate($connection, 'up');
        $connection->executeStatement(sprintf("INSERT INTO %s (project, head) VALUES ('beta', 'def456')", $table));

        self::assertSame([['head' => 'abc123', 'sent_by_round' => null, $belongsTo => null], ['head' => 'def456', 'sent_by_round' => null, $belongsTo => null]], $connection->fetchAllAssociative(sprintf('SELECT head, sent_by_round, %s FROM %s ORDER BY project', $belongsTo, $table)));
    }

    #[TestWith(['landing_head'])]
    #[TestWith(['landing_attempt'])]
    public function testTheWayBackDropsTheRoundAndKeepsTheRow(string $table): void
    {
        $connection = $this->landingsOnSqlite();
        $this->migrate($connection, 'up');
        $connection->executeStatement(sprintf("INSERT INTO %s (project, head, sent_by_round) VALUES ('alpha', 'abc123', '019b0000-0000-7000-8000-000000000001')", $table));

        $this->migrate($connection, 'down');

        self::assertSame([['project' => 'alpha', 'head' => 'abc123']], $connection->fetchAllAssociative(sprintf('SELECT * FROM %s', $table)));
    }

    private function landingsOnSqlite(): Connection
    {
        // Read once, because the kernel's connection registers the column type the migration names.
        self::getContainer()->get('doctrine.dbal.default_connection');
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach (['landing_head', 'landing_attempt'] as $table) {
            $connection->executeStatement(sprintf('CREATE TABLE %s (project VARCHAR(255) NOT NULL, head VARCHAR(64) NOT NULL, PRIMARY KEY (project))', $table));
        }

        return $connection;
    }

    private function migrate(Connection $connection, string $direction): void
    {
        $migration = new Version20261227130000($connection, new NullLogger());
        $schema = $connection->createSchemaManager()->introspectSchema();
        'up' === $direction ? $migration->up($schema) : $migration->down($schema);

        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }
    }
}
