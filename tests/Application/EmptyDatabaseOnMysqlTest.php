<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

#[Group('persistence')]
#[CoversClass(KeptMysqlSchema::class)]
final class EmptyDatabaseOnMysqlTest extends KernelTestCase
{
    public function testAResetOfAnUnchangedSchemaKeepsATableNoTestUsed(): void
    {
        $this->markTheBuiltSchema();

        EmptyDatabase::rowsIn(self::getContainer());

        self::assertSame('kept', $this->comment());
    }

    public function testAResetDropsATriggerATestLeftBehind(): void
    {
        $this->connection()->executeStatement("CREATE TRIGGER cooldown_no_delete BEFORE DELETE ON budget_account_cooldown FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'kept'");

        EmptyDatabase::rowsIn(self::getContainer());

        self::assertEquals(0, $this->connection()->fetchOne('SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = DATABASE()'));
    }

    public function testAResetDropsATableATestLeftBehind(): void
    {
        $this->connection()->executeStatement('CREATE TABLE left_behind (id INTEGER PRIMARY KEY)');

        EmptyDatabase::rowsIn(self::getContainer());

        self::assertEquals(0, $this->connection()->fetchOne("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'left_behind'"));
    }

    public function testAResetRestoresAnIndexATestDropped(): void
    {
        $this->connection()->executeStatement('ALTER TABLE ledger_event DROP INDEX ledger_event_kind_position');

        EmptyDatabase::rowsIn(self::getContainer());

        self::assertNotEquals(0, $this->connection()->fetchOne("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND index_name = 'ledger_event_kind_position'"));
    }

    public function testAResetLeavesForeignKeyChecksAsTheyWere(): void
    {
        foreach ([0, 1] as $enforced) {
            $this->connection()->executeStatement(sprintf('SET SESSION foreign_key_checks = %d', $enforced));

            EmptyDatabase::rowsIn(self::getContainer());

            self::assertEquals($enforced, $this->connection()->fetchOne('SELECT @@SESSION.foreign_key_checks'));
        }
    }

    protected function setUp(): void
    {
        if (!$this->connection()->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            self::markTestSkipped('Only MySQL and MariaDB keep their schema this way.');
        }

        EmptyDatabase::rowsIn(self::getContainer());
    }

    // A comment the mapping does not have, remembered as part of the schema, so only a rebuild can remove it.
    private function markTheBuiltSchema(): void
    {
        $connection = $this->connection();
        $connection->executeStatement("ALTER TABLE budget_account_cooldown COMMENT = 'kept'");
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        new KeptMysqlSchema($connection, new SchemaTool($entities)->getCreateSchemaSql($entities->getMetadataFactory()->getAllMetadata()))->remember();
    }

    private function comment(): mixed
    {
        return $this->connection()->fetchOne("SELECT table_comment FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'budget_account_cooldown'");
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
