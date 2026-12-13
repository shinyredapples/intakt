<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261213100000;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

// Covers nothing because the migrations bundle loads migrations by path, so their classes do not exist when PHPUnit reads the attributes.
#[Group('persistence')]
#[CoversNothing]
final class LedgerCurrentBuildStepMigrationTest extends TestCase
{
    // Only the mark at 0, so every step stored before the upgrade lies after it and the board reads them all until an append keeps them.
    public function testTheTableStartsWithTheMarkBeforeEveryStoredStep(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        $this->migrate($connection, up: true);

        self::assertSame([['task_key' => '', 'position' => 0]], $connection->fetchAllAssociative('SELECT task_key, position FROM ledger_current_build_step'));
    }

    public function testTheWayBackDropsTheTable(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->migrate($connection, up: true);

        $this->migrate($connection, up: false);

        self::assertSame([], $connection->fetchFirstColumn("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'ledger_current_build_step'"));
    }

    private function migrate(Connection $connection, bool $up): void
    {
        $migration = new Version20261213100000($connection, new NullLogger());
        $up ? $migration->up(new Schema()) : $migration->down(new Schema());

        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement(), array_values($query->getParameters()));
        }
    }
}
