<?php

declare(strict_types=1);

namespace Intakt\Tests\Support;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Symfony\Component\Uid\Uuid;

// The usage of months of reviews, as the ledger of a long-running install holds it, so a test can show a reader stays within the memory limit as the ledger grows.
final readonly class LargeLedgerHistory
{
    public const int CALLS = 25_000;

    public const int EVENTS = 2 * self::CALLS;

    public const string MODEL = 'large-ledger-model';

    public function __construct(private Connection $connection)
    {
    }

    // Written straight to the table in one transaction, because appending fifty thousand events one by one would take minutes, on a connection of its own, because the test environment's query log would keep every insert; each call of a round of its own, as the usage of earlier reviews.
    public function record(DateTimeImmutable $at): void
    {
        $connection = DriverManager::getConnection($this->connection->getParams());
        $connection->beginTransaction();

        for ($call = 0; $call < self::CALLS; ++$call) {
            $this->insertUsage($connection, self::startedRow('history-'.$call, Uuid::v7()->toRfc4122()), $at);
            $this->insertUsage($connection, self::settledRow('history-'.$call), $at);
        }

        $connection->commit();
        $connection->close();
    }

    public function events(): int
    {
        $events = $this->connection->fetchOne('SELECT COUNT(*) FROM ledger_event');

        return is_numeric($events) ? (int) $events : 0;
    }

    public static function startedRow(string $call, string $round): string
    {
        return json_encode(['call' => $call, 'phase' => 'started', 'project' => 'alpha', 'tier' => 'standard', 'round' => $round, 'model' => self::MODEL], JSON_THROW_ON_ERROR);
    }

    // Five usages, as a reviewer's call that ran several turns records, so a row weighs about what it weighs on an install.
    public static function settledRow(string $call): string
    {
        $usage = ['account' => null, 'model' => self::MODEL, 'prompt' => 1000, 'completion' => 200, 'thinking' => null, 'tool' => null, 'cached' => null, 'cache_creation' => null, 'cache_read' => null, 'total' => 1200, 'remaining' => null, 'remaining_minute' => null, 'remaining_month' => null];

        return json_encode(['call' => $call, 'phase' => 'settled', 'usages' => array_fill(0, 5, $usage)], JSON_THROW_ON_ERROR);
    }

    private function insertUsage(Connection $connection, string $payload, DateTimeImmutable $at): void
    {
        $connection->insert('ledger_event', ['id' => Uuid::v7(), 'kind' => LedgerEventKind::UsageRecorded->value, 'payload' => $payload, 'recorded_at' => $at], ['id' => 'uuid', 'recorded_at' => 'utc_datetime_immutable']);
    }
}
