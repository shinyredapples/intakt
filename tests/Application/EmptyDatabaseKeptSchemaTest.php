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

    public function testAResetDropsATriggerATestLeftBehind(): void
    {
        if ($this->onPostgresql()) {
            $this->connection()->executeStatement("CREATE OR REPLACE FUNCTION pg_temp.keep_cooldown() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'kept'; END $$");
        }
        $this->connection()->executeStatement(sprintf('CREATE TRIGGER cooldown_no_delete BEFORE DELETE ON budget_account_cooldown %s', match (true) {
            $this->onSqlite() => "BEGIN SELECT RAISE(ABORT, 'kept'); END",
            $this->onPostgresql() => 'FOR EACH ROW EXECUTE FUNCTION pg_temp.keep_cooldown()',
            default => "FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'kept'",
        }));
        $this->writeCooldown();

        EmptyDatabase::rowsIn(self::getContainer());

        self::assertEquals(0, $this->connection()->fetchOne('SELECT COUNT(*) FROM budget_account_cooldown'));
        self::assertEquals(0, $this->connection()->fetchOne(match (true) {
            $this->onSqlite() => "SELECT COUNT(*) FROM sqlite_master WHERE type = 'trigger'",
            $this->onPostgresql() => 'SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = current_schema()',
            default => 'SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = DATABASE()',
        }));
    }

    public function testAResetLeavesForeignKeyChecksAsTheyWere(): void
    {
        $this->skipWithoutTheRightToTurnForeignKeysOff();

        // By the role on PostgreSQL, because its foreign key checks are triggers and only the replica role turns them off.
        [$values, $set, $read] = match (true) {
            $this->onSqlite() => [[0, 1], 'PRAGMA foreign_keys = %s', 'PRAGMA foreign_keys'],
            $this->onPostgresql() => [['replica', 'origin'], 'SET session_replication_role = %s', 'SHOW session_replication_role'],
            default => [[0, 1], 'SET SESSION foreign_key_checks = %s', 'SELECT @@SESSION.foreign_key_checks'],
        };

        foreach ($values as $enforced) {
            $this->connection()->executeStatement(sprintf($set, $enforced));
            $this->writeCooldown();

            EmptyDatabase::rowsIn(self::getContainer());

            self::assertEquals($enforced, $this->connection()->fetchOne($read));
        }
    }

    // Tests that build the schema themselves leave an equal one behind, and a rebuild after each of them would cost its time again.
    public function testAnEqualSchemaATestBuiltIsTakenForTheBuiltOne(): void
    {
        $manager = $this->entities();
        $built = $this->rebuilds();
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($manager)->createSchema($manager->getMetadataFactory()->getAllMetadata());

        EmptyDatabase::rowsIn(self::getContainer());

        self::assertSame($built, $this->rebuilds());
    }

    // The mark is gone and the fingerprint is the mapped schema's again, so a schema with the mark is no longer taken for the built one.
    public function testAResetAfterTheMarkWasRemovedGivesTheMappedSchemaAgain(): void
    {
        $mapped = $this->mark();
        $this->markTheBuiltSchema();
        $this->unmarkTheBuiltSchema();
        if (!$this->onSqlite()) {
            self::assertSame($mapped, $this->mark());
            $this->commentOnTheTable('kept');
        }

        EmptyDatabase::rowsIn(self::getContainer());

        self::assertSame($mapped, $this->mark());
    }

    // Moved and not used, because a counter that gave no number is easily taken for an untouched one.
    public function testAResetRestartsACounterATestMoved(): void
    {
        if ($this->onPostgresql()) {
            $sequence = $this->connection()->fetchOne("SELECT pg_get_serial_sequence('budget_account_cooldown', 'position')");
            self::assertIsString($sequence);
        }
        $this->connection()->executeStatement(match (true) {
            $this->onSqlite() => "INSERT INTO sqlite_sequence (name, seq) VALUES ('budget_account_cooldown', 41)",
            $this->onPostgresql() => sprintf('ALTER SEQUENCE %s RESTART WITH 42', $sequence ?? ''),
            default => 'ALTER TABLE budget_account_cooldown AUTO_INCREMENT = 42',
        });

        EmptyDatabase::rowsIn(self::getContainer());

        $this->writeCooldown();
        self::assertEquals(1, $this->connection()->fetchOne('SELECT position FROM budget_account_cooldown'));
    }

    public function testAResetGivesBackAForeignKeyATestSwitchedOff(): void
    {
        $this->skipWithoutTheRightToTurnForeignKeysOff();
        $enforced = $this->enforcedForeignKeys();
        foreach (match (true) {
            $this->onSqlite() => ['DROP TABLE round_tool_call', 'CREATE TABLE round_tool_call (position INTEGER PRIMARY KEY)'],
            // Keeps the constraint and disables the internal triggers that enforce it.
            $this->onPostgresql() => ['ALTER TABLE round_tool_call DISABLE TRIGGER ALL'],
            default => [sprintf('ALTER TABLE round_tool_call DROP FOREIGN KEY %s', $this->foreignKeyOnMysql())],
        } as $statement) {
            $this->connection()->executeStatement($statement);
        }
        self::assertNotEquals($enforced, $this->enforcedForeignKeys());

        EmptyDatabase::rowsIn(self::getContainer());

        self::assertEquals($enforced, $this->enforcedForeignKeys());
    }

    protected function setUp(): void
    {
        EmptyDatabase::rowsIn(self::getContainer());
    }

    private function skipWithoutTheRightToTurnForeignKeysOff(): void
    {
        if ($this->onPostgresql() && true !== $this->connection()->fetchOne('SELECT rolsuper FROM pg_roles WHERE rolname = current_user')) {
            self::markTestSkipped('Only a superuser can turn the foreign key checks of PostgreSQL off.');
        }
    }

    private function enforcedForeignKeys(): mixed
    {
        return $this->connection()->fetchOne(match (true) {
            $this->onSqlite() => "SELECT COUNT(*) FROM pragma_foreign_key_list('round_tool_call')",
            $this->onPostgresql() => "SELECT COUNT(*) FROM pg_trigger WHERE tgrelid = 'round_tool_call'::regclass AND tgisinternal AND tgenabled = 'O'",
            default => "SELECT COUNT(*) FROM information_schema.referential_constraints WHERE constraint_schema = DATABASE() AND table_name = 'round_tool_call'",
        });
    }

    private function foreignKeyOnMysql(): string
    {
        $name = $this->connection()->fetchOne("SELECT constraint_name FROM information_schema.referential_constraints WHERE constraint_schema = DATABASE() AND table_name = 'round_tool_call'");
        self::assertIsString($name);

        return $name;
    }

    private function onPostgresql(): bool
    {
        return $this->connection()->getDatabasePlatform() instanceof PostgreSQLPlatform;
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

    // SQLite counts its schema changes. The servers do not, so a table gets a comment the mapping does not have, remembered as part of the schema: only a rebuild can remove it.
    private function markTheBuiltSchema(): mixed
    {
        if (!$this->onSqlite()) {
            $this->commentOnTheTable('kept');
            EmptyDatabase::keptSchema($this->connection())->remember();
            self::assertSame('kept', $this->mark());
        }

        return $this->mark();
    }

    private function writeCooldown(): void
    {
        $now = new DateTimeImmutable('2026-11-02T10:00:00+00:00');
        $this->entities()->persist(new AccountCooldownRecord(new Account(Provider::Anthropic, 'main'), $now->modify('+1 hour'), $now));
        $this->entities()->flush();
    }

    private function mark(): mixed
    {
        return $this->connection()->fetchOne(match (true) {
            $this->onSqlite() => 'PRAGMA schema_version',
            $this->onPostgresql() => "SELECT COALESCE(obj_description('watcher_boot_result'::regclass, 'pg_class'), '')",
            default => "SELECT table_comment FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'watcher_boot_result'",
        });
    }

    // The remembered schema has the mark, so the reset meets another one and rebuilds.
    private function unmarkTheBuiltSchema(): void
    {
        if (!$this->onSqlite()) {
            $this->commentOnTheTable('');
            EmptyDatabase::rowsIn(self::getContainer());
        }
    }

    private function commentOnTheTable(string $comment): void
    {
        $this->connection()->executeStatement(sprintf($this->onPostgresql() ? "COMMENT ON TABLE watcher_boot_result IS '%s'" : "ALTER TABLE watcher_boot_result COMMENT = '%s'", $comment));
    }

    private function entities(): EntityManagerInterface
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);

        return $entities;
    }

    // SQLite records no rebuild, so there it stays at none.
    private function rebuilds(): int
    {
        $file = SchemaRebuildTime::ofThisRun()->file;

        return is_file($file) ? count((array) file($file)) : 0;
    }
}
