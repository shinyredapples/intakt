<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Domain\AccountCooldownRecord;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;

#[Group('persistence')]
#[CoversNothing]
final class EmptyDatabaseKeptSchemaTest extends KernelTestCase
{
    public function testAResetOfAnUnchangedSchemaRebuildsNoTable(): void
    {
        try {
            $mark = $this->markTheBuiltSchema();
            $this->writeCooldown();

            EmptyDatabase::rowsIn(self::getContainer());

            self::assertSame($mark, $this->mark());
        } finally {
            $this->unmarkTheBuiltSchema();
        }
    }

    // The mark is gone and the fingerprint is the mapped schema's again, so a schema with the mark is no longer taken for the built one.
    public function testAResetAfterTheMarkWasRemovedGivesTheMappedSchemaAgain(): void
    {
        $mapped = $this->mark();
        $this->markTheBuiltSchema();
        $this->unmarkTheBuiltSchema();
        if (!$this->onSqlite()) {
            self::assertSame($mapped, $this->mark());
            $this->connection()->executeStatement("ALTER TABLE watcher_boot_result COMMENT = 'kept'");
        }

        EmptyDatabase::rowsIn(self::getContainer());

        self::assertSame($mapped, $this->mark());
    }

    public function testAResetDropsATriggerATestLeftBehind(): void
    {
        $this->connection()->executeStatement(sprintf('CREATE TRIGGER cooldown_no_delete BEFORE DELETE ON budget_account_cooldown %s', $this->onSqlite()
            ? "BEGIN SELECT RAISE(ABORT, 'kept'); END"
            : "FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'kept'"));
        $this->writeCooldown();

        EmptyDatabase::rowsIn(self::getContainer());

        self::assertEquals(0, $this->connection()->fetchOne('SELECT COUNT(*) FROM budget_account_cooldown'));
        self::assertEquals(0, $this->connection()->fetchOne($this->onSqlite()
            ? "SELECT COUNT(*) FROM sqlite_master WHERE type = 'trigger'"
            : 'SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = DATABASE()'));
    }

    public function testAResetLeavesForeignKeyChecksAsTheyWere(): void
    {
        foreach ([0, 1] as $enforced) {
            $this->connection()->executeStatement(sprintf($this->onSqlite() ? 'PRAGMA foreign_keys = %d' : 'SET SESSION foreign_key_checks = %d', $enforced));

            EmptyDatabase::rowsIn(self::getContainer());

            self::assertEquals($enforced, $this->connection()->fetchOne($this->onSqlite() ? 'PRAGMA foreign_keys' : 'SELECT @@SESSION.foreign_key_checks'));
        }
    }

    protected function setUp(): void
    {
        if ($this->connection()->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            self::markTestSkipped('PostgreSQL rebuilds the schema for every test.');
        }

        EmptyDatabase::rowsIn(self::getContainer());
    }

    // SQLite counts its schema changes. MySQL and MariaDB do not, so a table gets a comment the mapping does not have, remembered as part of the schema: only a rebuild can remove it.
    private function markTheBuiltSchema(): mixed
    {
        if (!$this->onSqlite()) {
            $entities = $this->entities();
            $this->connection()->executeStatement("ALTER TABLE watcher_boot_result COMMENT = 'kept'");
            new KeptMysqlSchema($this->connection(), new SchemaTool($entities)->getCreateSchemaSql($entities->getMetadataFactory()->getAllMetadata()))->remember();
            self::assertSame('kept', $this->mark());
        }

        return $this->mark();
    }

    // The remembered schema has the mark, so the reset meets another one and rebuilds.
    private function unmarkTheBuiltSchema(): void
    {
        if (!$this->onSqlite()) {
            $this->connection()->executeStatement("ALTER TABLE watcher_boot_result COMMENT = ''");
            EmptyDatabase::rowsIn(self::getContainer());
        }
    }

    private function writeCooldown(): void
    {
        $now = new DateTimeImmutable('2026-11-02T10:00:00+00:00');
        $this->entities()->persist(new AccountCooldownRecord(new Account(Provider::Anthropic, 'main'), $now->modify('+1 hour'), $now));
        $this->entities()->flush();
    }

    private function mark(): mixed
    {
        return $this->connection()->fetchOne($this->onSqlite()
            ? 'PRAGMA schema_version'
            : "SELECT table_comment FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'watcher_boot_result'");
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }

    private function onSqlite(): bool
    {
        return $this->connection()->getDatabasePlatform() instanceof SQLitePlatform;
    }

    private function entities(): EntityManagerInterface
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);

        return $entities;
    }
}
