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

    public function testTheWayBackOnPostgreSqlClearsStaleOwnerFindingsBeforeReturningToWholeSeconds(): void
    {
        self::assertSame([
            self::CLEAR_STALE_OWNER_FINDINGS,
            'ALTER TABLE review_round ALTER published_status_at TYPE TIMESTAMP(0) WITHOUT TIME ZONE',
            'ALTER TABLE review_round ALTER published_owner_findings_at TYPE TIMESTAMP(0) WITHOUT TIME ZONE',
        ], $this->statements(['driver' => 'pdo_pgsql', 'serverVersion' => '16'], 'down'));
    }

    public function testTheWayBackOnMySqlClearsStaleOwnerFindingsBeforeReturningToWholeSeconds(): void
    {
        self::assertSame([
            self::CLEAR_STALE_OWNER_FINDINGS,
            'ALTER TABLE review_round MODIFY published_status_at DATETIME DEFAULT NULL',
            'ALTER TABLE review_round MODIFY published_owner_findings_at DATETIME DEFAULT NULL',
        ], $this->statements(['driver' => 'pdo_mysql', 'serverVersion' => '8.4.0'], 'down'));
    }

    public function testTheWayBackOnSqliteOnlyClearsStaleOwnerFindings(): void
    {
        self::assertSame([self::CLEAR_STALE_OWNER_FINDINGS], $this->statements(['driver' => 'pdo_sqlite', 'memory' => true], 'down'));
    }

    public function testTheWayBackLeavesOwnerFindingsWrittenAMicrosecondApartInTheSameSecondUnknown(): void
    {
        $row = $this->afterTheWayBack('2026-12-14 10:00:00', '2026-12-14 10:00:00.000001');

        self::assertSame([null, '2026-12-14 10:00:00.000001'], $row);
    }

    public function testTheWayBackKeepsOwnerFindingsWrittenWithTheirStatusTime(): void
    {
        $row = $this->afterTheWayBack('2026-12-14 10:00:00.000001', '2026-12-14 10:00:00.000001');

        self::assertSame(['open', '2026-12-14 10:00:00.000001'], $row);
    }

    public function testTheWayBackLeavesARoundPublishedBeforeOwnerFindingsForTheRecovery(): void
    {
        $row = $this->afterTheWayBack('2026-12-14 10:00:00', null, null);

        self::assertSame([null, null], $row);
    }

    private const string CLEAR_STALE_OWNER_FINDINGS = 'UPDATE review_round SET published_owner_findings = NULL WHERE published_owner_findings_at <> published_status_at';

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

    /**
     * @return array{?string, ?string}
     */
    private function afterTheWayBack(string $statusAt, ?string $ownerFindingsAt, ?string $ownerFindings = 'open'): array
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE review_round (id INTEGER PRIMARY KEY, published_status_at DATETIME DEFAULT NULL, published_owner_findings VARCHAR(8) DEFAULT NULL, published_owner_findings_at DATETIME DEFAULT NULL)');
        $connection->insert('review_round', ['id' => 1, 'published_status_at' => $statusAt, 'published_owner_findings' => $ownerFindings, 'published_owner_findings_at' => $ownerFindingsAt]);

        $migration = new Version20261214100000($connection, new NullLogger());
        $migration->down(new Schema());
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }

        $row = $connection->fetchNumeric('SELECT published_owner_findings, published_owner_findings_at FROM review_round WHERE id = 1');
        self::assertIsArray($row);

        return [self::text($row[0] ?? null), self::text($row[1] ?? null)];
    }

    private static function text(mixed $value): ?string
    {
        return \is_string($value) ? $value : null;
    }
}
