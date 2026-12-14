<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use DateTimeImmutable;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Intakt\Core\Review\Infrastructure\MicrosecondDateTimeImmutableType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(MicrosecondDateTimeImmutableType::class)]
final class MicrosecondDateTimeImmutableTypeTest extends TestCase
{
    public function testAMomentWithAFractionIsWrittenWithItsMicroseconds(): void
    {
        self::assertSame('2026-12-12 10:00:00.000001', new MicrosecondDateTimeImmutableType()->convertToDatabaseValue(new DateTimeImmutable('2026-12-12 10:00:00.000001'), new SQLitePlatform()));
    }

    // As the plain type writes it, because the releases before compare the stored text of a whole second as written.
    public function testAWholeSecondIsWrittenWithoutAFraction(): void
    {
        self::assertSame('2026-12-12 10:00:00', new MicrosecondDateTimeImmutableType()->convertToDatabaseValue(new DateTimeImmutable('2026-12-12 10:00:00'), new SQLitePlatform()));
    }

    public function testAStoredFractionReadsBack(): void
    {
        self::assertSame('2026-12-12 10:00:00.250000', new MicrosecondDateTimeImmutableType()->convertToPHPValue('2026-12-12 10:00:00.25', new PostgreSQLPlatform())->format('Y-m-d H:i:s.u'));
    }

    public function testAStoredWholeSecondReadsBack(): void
    {
        self::assertSame('2026-12-12 10:00:00.000000', new MicrosecondDateTimeImmutableType()->convertToPHPValue('2026-12-12 10:00:00', new SQLitePlatform())->format('Y-m-d H:i:s.u'));
    }

    public function testPostgreSqlCreatesSixFractionalDigits(): void
    {
        self::assertSame('TIMESTAMP(6) WITHOUT TIME ZONE', new MicrosecondDateTimeImmutableType()->fractionalDeclaration(new PostgreSQLPlatform()));
    }

    public function testMySqlCreatesSixFractionalDigits(): void
    {
        self::assertSame('DATETIME(6)', new MicrosecondDateTimeImmutableType()->fractionalDeclaration(new MySQLPlatform()));
    }

    public function testMariaDbCreatesSixFractionalDigits(): void
    {
        self::assertSame('DATETIME(6)', new MicrosecondDateTimeImmutableType()->fractionalDeclaration(new MariaDBPlatform()));
    }

    public function testSqliteNeedsNoFractionalDeclaration(): void
    {
        self::assertNull(new MicrosecondDateTimeImmutableType()->fractionalDeclaration(new SQLitePlatform()));
    }

    // The parent's, because DBAL reads a stored column back without its fractional digits, and the schema validator compares the two by this declaration.
    public function testTheComparedDeclarationIsThePlainOne(): void
    {
        self::assertSame('TIMESTAMP(0) WITHOUT TIME ZONE', new MicrosecondDateTimeImmutableType()->getSQLDeclaration([], new PostgreSQLPlatform()));
    }
}
