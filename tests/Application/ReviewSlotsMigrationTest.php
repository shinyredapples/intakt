<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use DoctrineMigrations\Version20261214110000;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Uid\Uuid;
use UnexpectedValueException;

// Covers nothing because the migrations bundle loads migrations by path, so their classes do not exist when PHPUnit reads the attributes.
#[Group('persistence')]
#[CoversNothing]
final class ReviewSlotsMigrationTest extends TestCase
{
    private const string RUNNING = '0196a0a8-0000-7000-8000-000000000001';

    private const string JUDGED = '0196a0a8-0000-7000-8000-000000000002';

    public function testARoundStillRunningAtTheUpgradeKeepsHoldingItsReviewSlot(): void
    {
        $connection = $this->roundsOnSqlite();
        $this->round($connection, self::RUNNING, 'collecting');

        $this->migrate($connection, 'up');

        self::assertSame([self::RUNNING], $this->holding($connection));
    }

    public function testARoundWhoseVerdictWasRecordedBeforeTheUpgradeHoldsNoReviewSlot(): void
    {
        $connection = $this->roundsOnSqlite();
        $this->round($connection, self::RUNNING, 'complete');
        $this->round($connection, self::JUDGED, 'judged');

        $this->migrate($connection, 'up');

        self::assertSame([self::RUNNING], $this->holding($connection));
    }

    public function testTheWayBackDropsTheEndColumnAndKeepsTheRounds(): void
    {
        $connection = $this->roundsOnSqlite();
        $this->round($connection, self::JUDGED, 'judged');
        $this->migrate($connection, 'up');

        $this->migrate($connection, 'down');

        self::assertArrayNotHasKey('round_ended', $connection->createSchemaManager()->introspectTableColumnsByUnquotedName('watcher_started_round'));
        self::assertSame([self::JUDGED], $connection->fetchFirstColumn('SELECT round_id FROM watcher_started_round'));
    }

    // The review round id is binary, because Symfony's UUID type stores it so on SQLite and the migration must read that form too.
    private function roundsOnSqlite(): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE review_round (id BLOB NOT NULL, state VARCHAR(16) NOT NULL, PRIMARY KEY (id))');
        $connection->executeStatement('CREATE TABLE watcher_started_round (project VARCHAR(255) NOT NULL, round_id VARCHAR(36) NOT NULL, stale BOOLEAN DEFAULT 0 NOT NULL, PRIMARY KEY (round_id))');

        return $connection;
    }

    private function round(Connection $connection, string $id, string $state): void
    {
        $connection->insert('review_round', ['id' => Uuid::fromString($id)->toBinary(), 'state' => $state]);
        $connection->insert('watcher_started_round', ['project' => 'alpha', 'round_id' => $id]);
    }

    private function migrate(Connection $connection, string $direction): void
    {
        $migration = new Version20261214110000($connection, new NullLogger());
        $schema = $connection->createSchemaManager()->introspectSchema();
        'up' === $direction ? $migration->up($schema) : $migration->down($schema);

        foreach ($migration->getSql() as $query) {
            $types = array_map(static fn (mixed $type): ParameterType => $type instanceof ParameterType ? $type : throw new UnexpectedValueException('A parameter type the migration does not use.'), $query->getTypes());
            $connection->executeStatement($query->getStatement(), array_values($query->getParameters()), array_values($types));
        }
    }

    /**
     * @return list<mixed>
     */
    private function holding(Connection $connection): array
    {
        return $connection->fetchFirstColumn('SELECT round_id FROM watcher_started_round WHERE round_ended = ? ORDER BY round_id', [false], ['boolean']);
    }
}
