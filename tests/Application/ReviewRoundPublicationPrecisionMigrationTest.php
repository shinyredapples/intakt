<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261214100000;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

// Covers nothing because the migrations bundle loads migrations by path, so their classes do not exist when PHPUnit reads the attributes. The platforms come from the server version alone, so no server is reached.
#[CoversNothing]
final class ReviewRoundPublicationPrecisionMigrationTest extends TestCase
{
    public function testPostgreSqlKeepsTheMicrosecondsOfBothPublicationTimes(): void
    {
        self::assertSame([
            'ALTER TABLE review_round ALTER published_status_at TYPE TIMESTAMP(6) WITHOUT TIME ZONE',
            'ALTER TABLE review_round ALTER published_owner_findings_at TYPE TIMESTAMP(6) WITHOUT TIME ZONE',
        ], $this->statements(['driver' => 'pdo_pgsql', 'serverVersion' => '16'], 'up'));
    }

    public function testMySqlKeepsTheMicrosecondsOfBothPublicationTimes(): void
    {
        self::assertSame([
            'ALTER TABLE review_round MODIFY published_status_at DATETIME(6) DEFAULT NULL',
            'ALTER TABLE review_round MODIFY published_owner_findings_at DATETIME(6) DEFAULT NULL',
        ], $this->statements(['driver' => 'pdo_mysql', 'serverVersion' => '8.4.0'], 'up'));
    }

    public function testSqliteNeedsNoChangeToKeepTheMicroseconds(): void
    {
        self::assertSame([], $this->statements(['driver' => 'pdo_sqlite', 'memory' => true], 'up'));
    }

    public function testTheWayBackOnPostgreSqlReturnsToWholeSeconds(): void
    {
        self::assertSame([
            'ALTER TABLE review_round ALTER published_status_at TYPE TIMESTAMP(0) WITHOUT TIME ZONE',
            'ALTER TABLE review_round ALTER published_owner_findings_at TYPE TIMESTAMP(0) WITHOUT TIME ZONE',
        ], $this->statements(['driver' => 'pdo_pgsql', 'serverVersion' => '16'], 'down'));
    }

    public function testTheWayBackOnMySqlReturnsToWholeSeconds(): void
    {
        self::assertSame([
            'ALTER TABLE review_round MODIFY published_status_at DATETIME DEFAULT NULL',
            'ALTER TABLE review_round MODIFY published_owner_findings_at DATETIME DEFAULT NULL',
        ], $this->statements(['driver' => 'pdo_mysql', 'serverVersion' => '8.4.0'], 'down'));
    }

    /**
     * @param array{driver: 'pdo_pgsql'|'pdo_mysql'|'pdo_sqlite', serverVersion?: string, memory?: bool} $parameters
     *
     * @return list<string>
     */
    private function statements(array $parameters, string $direction): array
    {
        $migration = new Version20261214100000(DriverManager::getConnection($parameters), new NullLogger());
        'up' === $direction ? $migration->up(new Schema()) : $migration->down(new Schema());

        return array_values(array_map(static fn ($query): string => $query->getStatement(), $migration->getSql()));
    }
}
