<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use DoctrineMigrations\Version20261214120000;
use DoctrineMigrations\Version20261215170000;
use Intakt\Core\Dashboard\Infrastructure\CurrentBuildState;
use Intakt\Core\Ledger\Domain\ProjectionPosition;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;

// Covers nothing because the migrations bundle loads migrations by path, so their classes do not exist when PHPUnit reads the attributes.
#[Group('persistence')]
#[CoversNothing]
final class BuildStatePositionMigrationTest extends KernelTestCase
{
    // From a release before ledger_projection, whose table a dry run only queues, so the seed must be queued too.
    public function testADryRunPlansCreatingThePositionsAndSeedingTheBuildStateTogether(): void
    {
        EmptyDatabase::in(self::getContainer());
        $application = new Application(self::bootKernel());
        $application->setAutoExit(false);
        $console = new ApplicationTester($application);

        $console->run(['command' => 'doctrine:migrations:execute', 'versions' => [Version20261214120000::class, Version20261215170000::class], '--up' => true, '--dry-run' => true, '--no-interaction' => true]);

        $console->assertCommandIsSuccessful($console->getDisplay());
    }

    public function testTheUpgradeGivesTheBuildStateAPositionNothingAppliedYet(): void
    {
        $connection = $this->positionsOnSqlite();

        $this->migrate($connection, 'up');

        self::assertEquals([[CurrentBuildState::class, 0, 0]], $this->positions($connection));
    }

    public function testAnUpgradeAfterTheStateWasBuiltKeepsItsPositionAndLeavesItBehind(): void
    {
        $connection = $this->positionsOnSqlite();
        $connection->insert('ledger_projection', ['name' => CurrentBuildState::class, 'position' => 7, 'applied_rows' => 3]);
        $connection->insert('ledger_projection', ['name' => 'another state', 'position' => 5, 'applied_rows' => 2]);

        $this->migrate($connection, 'up');

        self::assertEquals([[CurrentBuildState::class, 7, ProjectionPosition::BEHIND], ['another state', 5, 2]], $this->positions($connection));
    }

    public function testTheWayBackRemovesAPositionNothingApplied(): void
    {
        $connection = $this->positionsOnSqlite();
        $this->migrate($connection, 'up');

        $this->migrate($connection, 'down');

        self::assertSame([], $this->positions($connection));
    }

    public function testTheWayBackKeepsAPositionACatchUpMoved(): void
    {
        $connection = $this->positionsOnSqlite();
        $connection->insert('ledger_projection', ['name' => CurrentBuildState::class, 'position' => 7, 'applied_rows' => 3]);

        $this->migrate($connection, 'down');

        self::assertEquals([[CurrentBuildState::class, 7, 3]], $this->positions($connection));
    }

    private function positionsOnSqlite(): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE ledger_projection (name VARCHAR(255) NOT NULL, position BIGINT NOT NULL, applied_rows BIGINT NOT NULL, PRIMARY KEY (name))');

        return $connection;
    }

    private function migrate(Connection $connection, string $direction): void
    {
        $migration = new Version20261215170000($connection, new NullLogger());
        $schema = $connection->createSchemaManager()->introspectSchema();
        'up' === $direction ? $migration->up($schema) : $migration->down($schema);

        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement(), array_values($query->getParameters()));
        }
    }

    /**
     * @return list<list<mixed>>
     */
    private function positions(Connection $connection): array
    {
        return $connection->fetchAllNumeric('SELECT name, position, applied_rows FROM ledger_projection ORDER BY name');
    }
}
