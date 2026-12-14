<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\TypeRegistry;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Intakt\Core\Review\Infrastructure\MicrosecondDateTimeImmutableType;
use Intakt\Core\Review\Infrastructure\WidenMicrosecondColumns;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(WidenMicrosecondColumns::class)]
#[CoversClass(MicrosecondDateTimeImmutableType::class)]
final class WidenMicrosecondColumnsTest extends TestCase
{
    public function testAMicrosecondColumnOnPostgreSqlIsCreatedWithSixFractionalDigits(): void
    {
        self::assertSame('TIMESTAMP(6) WITHOUT TIME ZONE', $this->widened(new PostgreSQLPlatform())->getColumn('published_status_at')->getColumnDefinition());
    }

    public function testAMicrosecondColumnOnMySqlIsCreatedWithSixFractionalDigits(): void
    {
        self::assertSame('DATETIME(6)', $this->widened(new MySQLPlatform())->getColumn('published_status_at')->getColumnDefinition());
    }

    // The CI failure this guards against: a test builds a SQLite schema with the listeners of a manager whose default connection is a server, so the platform comes from the manager that builds the schema.
    public function testAMicrosecondColumnOnSqliteKeepsThePlainDeclaration(): void
    {
        self::assertNull($this->widened(new SQLitePlatform())->getColumn('published_status_at')->getColumnDefinition());
    }

    public function testAPlainTimeColumnIsLeftAsMapped(): void
    {
        self::assertNull($this->widened(new PostgreSQLPlatform())->getColumn('published_at')->getColumnDefinition());
    }

    // The CI failure this guards against: DBAL reads a TIMESTAMP(6) column back as a plain time column, so the schema validator must see the two as equal.
    public function testAWidenedColumnMatchesTheColumnDbalReadsBackFromPostgreSql(): void
    {
        $platform = new PostgreSQLPlatform();
        $widened = $this->widened($platform)->getColumn('published_status_at');
        $readBack = Column::editor()->setUnquotedName('published_status_at')->setTypeName('datetime')->setNotNull(false)->create();
        $readBack->setTypeProvider(self::types());

        self::assertTrue($platform->columnsEqual($widened, $readBack));
    }

    public function testAWidenedColumnIsCreatedWithItsFractionalDigits(): void
    {
        $platform = new PostgreSQLPlatform();

        self::assertStringContainsString('published_status_at TIMESTAMP(6) WITHOUT TIME ZONE', implode("\n", $platform->getCreateTableSQL($this->widened($platform))));
    }

    // Registered as config/packages/doctrine.yaml registers it, because a column names its type and the platform looks it up by that name.
    private static function types(): TypeRegistry
    {
        return new TypeRegistry([MicrosecondDateTimeImmutableType::NAME => MicrosecondDateTimeImmutableType::class]);
    }

    private function widened(AbstractPlatform $platform): Table
    {
        $platform->setTypeProvider(self::types());
        $connection = self::createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);
        $manager = self::createStub(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($connection);
        $table = Table::editor()->setUnquotedName('review_round')->setTypeProvider(self::types())->setColumns(
            Column::editor()->setUnquotedName('published_at')->setTypeName('datetime_immutable')->setNotNull(false)->create(),
            Column::editor()->setUnquotedName('published_status_at')->setTypeName(MicrosecondDateTimeImmutableType::NAME)->setNotNull(false)->create(),
        )->create();
        $args = new GenerateSchemaEventArgs($manager, new Schema([$table]));

        new WidenMicrosecondColumns()->postGenerateSchema($args);

        return $args->getSchema()->getTable('review_round');
    }
}
