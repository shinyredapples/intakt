<?php

declare(strict_types=1);

namespace Intakt\Tests\Support;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Symfony\Component\Uid\Uuid;

// The judged rounds of months of reviews of one project, with the usage of their calls, as the ledger of a long-running install holds them, so a test can show a reader stays within the memory limit as the ledger grows and still counts every round.
final readonly class LargeLedgerHistory
{
    // Shaped like the install that ran out of memory, because only that shape shows its reads stay bounded: about twenty events a round, as its reviewers' calls, its own rows and the watcher's lines add up, a pull request reviewed over a few rounds; the rows a card reads only for a running round are left out, as every round here is judged.
    public const int ROUNDS = 2_500;

    public const int CALLS_PER_ROUND = 10;

    // Every twenty-fifth call is cut off before its ending, because a worker that died mid-call leaves such calls and the cards still price them.
    public const int CUT_OFF_EVERY = 25;

    public const int CALLS = self::ROUNDS * self::CALLS_PER_ROUND;

    // A whole division, because the calls are a multiple of CUT_OFF_EVERY.
    public const int SETTLED = self::CALLS - self::CALLS / self::CUT_OFF_EVERY;

    public const int EVENTS = 2 * self::ROUNDS + self::CALLS + self::SETTLED;

    // Five usages of 1,200 tokens on every settled call and none on a call cut off, because those are the rows settled() writes.
    public const int TOKENS = self::SETTLED * 5 * 1200;

    public const int REVIEWS = self::ROUNDS / self::ROUNDS_PER_CHANGE;

    public const string MODEL = 'large-ledger-model';

    private const int ROUNDS_PER_CHANGE = 4;

    public function __construct(private Connection $connection, private string $project)
    {
    }

    // Written straight to the table in one transaction, because appending fifty thousand events one by one would take minutes, on a connection of its own, because the test environment's query log would keep every insert; each round started, its calls recorded and then judged, as a review runs, a minute after the round before and ending before the given moment, because the board takes its newest cards by time.
    public function record(DateTimeImmutable $at): void
    {
        $connection = DriverManager::getConnection($this->connection->getParams());
        $connection->beginTransaction();

        for ($round = 0; $round < self::ROUNDS; ++$round) {
            $this->round($connection, $round, $at->modify(sprintf('-%d minutes', self::ROUNDS - $round)));
        }

        $connection->commit();
        $connection->close();
    }

    public function events(): int
    {
        $events = $this->connection->fetchOne('SELECT COUNT(*) FROM ledger_event');

        return is_numeric($events) ? (int) $events : 0;
    }

    private function round(Connection $connection, int $index, DateTimeImmutable $at): void
    {
        $round = Uuid::v7()->toRfc4122();
        $change = 1000 + intdiv($index, self::ROUNDS_PER_CHANGE);
        self::insert($connection, self::event(LedgerEventKind::ReviewStarted, ['round' => $round, 'project' => $this->project, 'reviewers' => 1, 'change' => 'https://github.com/acme/widgets/pull/'.$change, 'number' => 1 + $index % self::ROUNDS_PER_CHANGE, 'task' => 'Task '.$change, 'quorum' => 'all']), $at);

        for ($call = 0; $call < self::CALLS_PER_ROUND; ++$call) {
            $id = 'history-'.$index.'-'.$call;
            self::insert($connection, self::event(LedgerEventKind::UsageRecorded, ['call' => $id, 'phase' => 'started', 'project' => $this->project, 'tier' => 'standard', 'round' => $round, 'model' => self::MODEL]), $at);

            if (0 !== ($index * self::CALLS_PER_ROUND + $call + 1) % self::CUT_OFF_EVERY) {
                self::insert($connection, self::event(LedgerEventKind::UsageRecorded, self::settled($id)), $at);
            }
        }

        self::insert($connection, self::event(LedgerEventKind::JudgeDone, ['round' => $round, 'act' => [], 'follow_ups' => [], 'findings' => [], 'dropped' => [], 'fallback' => false]), $at);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function event(LedgerEventKind $kind, array $payload): LedgerEvent
    {
        return new LedgerEvent($kind, json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private static function insert(Connection $connection, LedgerEvent $event, DateTimeImmutable $at): void
    {
        $connection->insert('ledger_event', ['id' => Uuid::v7(), 'kind' => $event->kind->value, 'payload' => $event->payload, 'recorded_at' => $at], ['id' => 'uuid', 'recorded_at' => 'utc_datetime_immutable']);
    }

    // Five usages, as a reviewer's call that ran several turns records, so a row weighs about what it weighs on an install.
    /**
     * @return array<string, mixed>
     */
    private static function settled(string $call): array
    {
        $usage = ['account' => null, 'model' => self::MODEL, 'prompt' => 1000, 'completion' => 200, 'thinking' => null, 'tool' => null, 'cached' => null, 'cache_creation' => null, 'cache_read' => null, 'total' => 1200, 'remaining' => null, 'remaining_minute' => null, 'remaining_month' => null];

        return ['call' => $call, 'phase' => 'settled', 'usages' => array_fill(0, 5, $usage)];
    }
}
