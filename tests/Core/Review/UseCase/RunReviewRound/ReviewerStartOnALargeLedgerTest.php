<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Infrastructure\DoctrineLedger;
use Intakt\Core\Review\Contract\SessionSummaries;
use Intakt\Core\Review\Contract\SessionSummary;
use Intakt\Core\Review\Infrastructure\StoredSessionSummaries;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Core\Review\UseCase\ReviewChange\RoundUsageRows;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Uid\Uuid;

// On SQLite with the ledger an install reached after months of reviews, because a worker that read every usage row to price one round ran out of memory as soon as it started a reviewer. On another database the test skips, as the other SQLite-only tests of this folder do.
#[Group('persistence')]
#[CoversClass(RoundLedgerReading::class)]
#[CoversClass(RoundUsageRows::class)]
#[UsesClass(StoredSessionSummaries::class)]
#[UsesClass(ReviewWithReviewerHandler::class)]
#[UsesClass(DoctrineLedger::class)]
final class ReviewerStartOnALargeLedgerTest extends KernelTestCase
{
    private const int HISTORY_CALLS = 25_000;
    private const int MEMORY_LIMIT = 128 * 1024 * 1024;
    private const string UNPRICED_MODEL = 'large-ledger-model';

    private RoundFixture $fixture;

    // A process of its own, so the memory earlier tests of the suite still hold does not count against the limit.
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAReviewerStartsWithFiftyThousandLedgerEventsAndItsRoundIsPricedWithinTheMemoryLimit(): void
    {
        if (!$this->connection()->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('The out-of-memory starts were seen on SQLite, and the history is written straight to its table on a connection of its own.');
        }

        $round = $this->fixture->start(1)->id()->toRfc4122();
        $reviewerId = $this->fixture->bus->messages[0]->reviewerId;
        $this->recordCallOfRound($round);
        $this->recordHistory();
        $this->fixture->entities->clear();
        $summary = null;
        $this->fixture->updates->whilePublishingNextRoundChange = static function () use ($round, &$summary): void {
            $summary = self::getContainer()->get(SessionSummaries::class)->ofRound($round);
        };

        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $this->fixture->deliver($this->fixture->bus->messages[0], new VerdictPerRole());
        $peak = memory_get_peak_usage();

        self::assertGreaterThanOrEqual(2 * self::HISTORY_CALLS, $this->ledgerEvents());
        self::assertSame([$reviewerId], $this->fixture->updates->started);
        self::assertInstanceOf(SessionSummary::class, $summary);
        self::assertSame([self::UNPRICED_MODEL], [...$summary->cost->unpriced]);
        self::assertLessThan(self::MEMORY_LIMIT, $peak, sprintf('Starting the reviewer peaked at %d bytes, %d above the %d in use before.', $peak, $peak - $before, $before));
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
    }

    private function connection(): Connection
    {
        return $this->fixture->entities->getConnection();
    }

    // Appended through the ledger, because the round's own call must be found the way the vendor records it: a started row naming the round and a settled row with its tokens.
    private function recordCallOfRound(string $round): void
    {
        foreach ([$this->startedRow('round-call', $round), $this->settledRow('round-call')] as $payload) {
            self::assertTrue($this->fixture->ledger()->append(new LedgerEvent(LedgerEventKind::UsageRecorded, $payload))->succeeded());
        }
    }

    private function startedRow(string $call, string $round): string
    {
        return json_encode(['call' => $call, 'phase' => 'started', 'project' => 'alpha', 'tier' => 'standard', 'round' => $round, 'model' => self::UNPRICED_MODEL], JSON_THROW_ON_ERROR);
    }

    // Five usages, as a reviewer's call that ran several turns records, so a row weighs about what it weighs on an install.
    private function settledRow(string $call): string
    {
        $usage = ['account' => null, 'model' => self::UNPRICED_MODEL, 'prompt' => 1000, 'completion' => 200, 'thinking' => null, 'tool' => null, 'cached' => null, 'cache_creation' => null, 'cache_read' => null, 'total' => 1200, 'remaining' => null, 'remaining_minute' => null, 'remaining_month' => null];

        return json_encode(['call' => $call, 'phase' => 'settled', 'usages' => array_fill(0, 5, $usage)], JSON_THROW_ON_ERROR);
    }

    // Written straight to the table in one transaction, because appending fifty thousand events one by one would take minutes, on a connection of its own, because the test environment's query log would keep every insert; each call of another round, as the usage of earlier reviews.
    private function recordHistory(): void
    {
        $connection = DriverManager::getConnection($this->connection()->getParams());
        $connection->beginTransaction();

        for ($call = 0; $call < self::HISTORY_CALLS; ++$call) {
            $round = Uuid::v7()->toRfc4122();
            $this->insertUsage($connection, $this->startedRow('history-'.$call, $round));
            $this->insertUsage($connection, $this->settledRow('history-'.$call));
        }

        $connection->commit();
        $connection->close();
    }

    private function insertUsage(Connection $connection, string $payload): void
    {
        $connection->insert('ledger_event', ['id' => Uuid::v7(), 'kind' => LedgerEventKind::UsageRecorded->value, 'payload' => $payload, 'recorded_at' => $this->fixture->clock->now()], ['id' => 'uuid', 'recorded_at' => 'utc_datetime_immutable']);
    }

    private function ledgerEvents(): int
    {
        $events = $this->connection()->fetchOne('SELECT COUNT(*) FROM ledger_event');
        self::assertIsNumeric($events);

        return (int) $events;
    }
}
