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
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Tools\Event\GenerateSchemaTableEventArgs;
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
        $readBack = Column::editor()->setUnquotedName('published_status_at')->setTypeName('datetime')->setNotNull(false)->create();

        self::assertTrue($platform->columnsEqual($this->widened($platform)->getColumn('published_status_at'), $readBack));
    }

    public function testAWidenedColumnIsCreatedWithItsFractionalDigits(): void
    {
        $platform = new PostgreSQLPlatform();

        self::assertStringContainsString('published_status_at TIMESTAMP(6) WITHOUT TIME ZONE', implode("\n", $platform->getCreateTableSQL($this->widened($platform))));
    }

    // Registered as config/packages/doctrine.yaml registers it, because a column names its type and the table editor looks it up by that name.
    protected function setUp(): void
    {
        if (!Type::hasType('microsecond_datetime_immutable')) {
            Type::addType('microsecond_datetime_immutable', MicrosecondDateTimeImmutableType::class);
        }
    }

    private function widened(AbstractPlatform $platform): Table
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);
        $table = Table::editor()->setUnquotedName('review_round')->setColumns(
            Column::editor()->setUnquotedName('published_at')->setTypeName('datetime_immutable')->setNotNull(false)->create(),
            Column::editor()->setUnquotedName('published_status_at')->setTypeName('microsecond_datetime_immutable')->setNotNull(false)->create(),
        )->create();
        $args = new GenerateSchemaTableEventArgs($this->createStub(ClassMetadata::class), new Schema(), $table);

        new WidenMicrosecondColumns($connection)->postGenerateSchemaTable($args);

        return $args->getClassTable();
    }
}
