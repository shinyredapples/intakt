<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Name\OptionallyQualifiedName;
use Doctrine\Migrations\AbstractMigration;
use DoctrineMigrations\Version20261220110000;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

// Covers nothing because the migrations bundle loads migrations by path, so their classes do not exist when PHPUnit reads the attributes.
#[Group('persistence')]
#[CoversNothing]
final class ReviewRoundPublicationRetryMigrationTest extends TestCase
{
    public function testARoundJudgedBeforeTheMigrationHasNoDeadlineAndNoRetries(): void
    {
        $connection = $this->roundsOnSqlite();
        $connection->executeStatement("INSERT INTO review_round (id, state) VALUES ('0196a0a8-0000-7000-8000-000000000001', 'judged')");

        $this->migrate($connection, 'up');

        self::assertSame([['publication_retry_at' => null, 'publication_retries' => 0]], $connection->fetchAllAssociative('SELECT publication_retry_at, publication_retries FROM review_round'));
    }

    // A rollback swaps the image and keeps the database, so the release before must still store its rounds on the new schema.
    public function testTheReleaseBeforeStoresARoundWithoutTheRetryColumns(): void
    {
        $connection = $this->roundsOnSqlite();
        $this->migrate($connection, 'up');

        $connection->executeStatement("INSERT INTO review_round (id, state) VALUES ('0196a0a8-0000-7000-8000-000000000002', 'judged')");

        self::assertEquals([0], $connection->fetchFirstColumn('SELECT publication_retries FROM review_round'));
    }

    public function testTheWayBackDropsTheRetryColumnsAndKeepsTheRounds(): void
    {
        $connection = $this->roundsOnSqlite();
        $this->migrate($connection, 'up');
        $connection->executeStatement("INSERT INTO review_round (id, state) VALUES ('0196a0a8-0000-7000-8000-000000000003', 'judged')");

        $this->migrate($connection, 'down');

        $columns = array_map(static fn (Column $column): string => $column->getObjectName()->getIdentifier()->getValue(), $connection->createSchemaManager()->introspectTableColumns(OptionallyQualifiedName::unquoted('review_round')));
        self::assertSame([['id', 'state'], ['judged']], [$columns, $connection->fetchFirstColumn('SELECT state FROM review_round')]);
    }

    private function roundsOnSqlite(): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE review_round (id CHAR(36) NOT NULL, state VARCHAR(16) NOT NULL, PRIMARY KEY (id))');

        return $connection;
    }

    private function migrate(Connection $connection, string $direction): void
    {
        $migration = new Version20261220110000($connection, new NullLogger());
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
