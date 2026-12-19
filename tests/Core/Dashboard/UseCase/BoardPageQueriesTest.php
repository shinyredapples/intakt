<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Dashboard\Infrastructure\BoardLedgerRead;
use Intakt\Core\Dashboard\UseCase\ShowBoard\ShowBoardController;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\WebTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bridge\Doctrine\DataCollector\DoctrineDataCollector;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpKernel\Profiler\Profile;
use Symfony\Component\HttpKernel\Profiler\Profiler;
use Symfony\Component\Uid\Uuid;

// Measured with the profiler on the real Doctrine ledger and stored rounds, because a board that reads per row of history, or a round's diff, shows up only in its queries (#5268). The rows are stored straight into their tables at chosen places, so older history can sit before the shown reviews as it does on an install that grew.
#[Group('persistence')]
#[CoversClass(ShowBoardController::class)]
#[CoversClass(BoardLedgerRead::class)]
final class BoardPageQueriesTest extends WebTestCase
{
    private const int SHOWN_FROM = 1_000_000;

    private const int REVIEWS = 6;

    private const string DIFF = "+ a line of the change under review\n";

    private KernelBrowser $browser;

    private Connection $connection;

    private int $position = self::SHOWN_FROM;

    private DateTimeImmutable $at;

    public function testTwiceTheHistoryBeforeTheShownReviewsRunsTheSameQueries(): void
    {
        $this->givenReviewsWithTheirReviewersAndCalls();
        $before = $this->queriesOfTheBoard();
        $rowsBefore = $this->rowsOfTheSharedRead();

        $this->givenAsMuchOlderHistoryOfCallsAndPicks();

        self::assertSame(array_column($before, 'sql'), array_column($this->queriesOfTheBoard(), 'sql'));
        self::assertSame($rowsBefore, $this->rowsOfTheSharedRead());
    }

    public function testTheBoardReadsNoDiffOfAStoredRound(): void
    {
        $this->givenReviewsWithTheirReviewersAndCalls();

        $diffReads = array_filter($this->queriesOfTheBoard(), static fn (array $query): bool => 1 === preg_match('/\bdiff\b/i', $query['sql']));

        self::assertSame([], array_values($diffReads));
    }

    public function testTheBoardReadsTheStoredRoundsItPlaces(): void
    {
        $this->givenReviewsWithTheirReviewersAndCalls();

        $roundReads = array_filter($this->queriesOfTheBoard(), static fn (array $query): bool => str_contains($query['sql'], 'review_round'));

        self::assertNotSame([], $roundReads);
    }

    protected function setUp(): void
    {
        $this->browser = self::createClient(server: ['HTTP_HOST' => 'localhost:7780']);
        $this->browser->disableReboot();
        self::clockAt('2026-12-19 12:00:00 UTC');
        EmptyDatabase::rowsIn(self::getContainer());
        $registry = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);
        $connection = $registry->getConnection();
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $this->at = new DateTimeImmutable('2026-12-19 08:00:00', new DateTimeZone('UTC'));
    }

    // Two rounds a review, the last one still in review, because the board then reads reviewer and usage rows for cards in two columns, as on the measurement fixture (#5268).
    private function givenReviewsWithTheirReviewersAndCalls(): void
    {
        foreach (range(1, self::REVIEWS) as $change) {
            foreach ([1, 2] as $number) {
                $this->round($change, $number);
            }
        }
    }

    /**
     * @return list<array{sql: string}>
     */
    private function queriesOfTheBoard(): array
    {
        // The kernel is not rebooted before the request, so without this the profile would also count the queries that wrote the rows.
        $profiler = self::getContainer()->get('profiler');
        self::assertInstanceOf(Profiler::class, $profiler);
        $profiler->reset();
        $this->browser->enableProfiler();
        $this->browser->request('GET', '/?board');
        self::assertResponseIsSuccessful();
        $profile = $this->browser->getProfile();
        self::assertInstanceOf(Profile::class, $profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);
        $logged = $collector->getQueries()['default'] ?? [];
        self::assertIsArray($logged);

        return array_values(array_map(static fn (mixed $query): array => ['sql' => is_array($query) && is_string($query['sql'] ?? null) ? $query['sql'] : ''], $logged));
    }

    private function rowsOfTheSharedRead(): int
    {
        $read = self::getContainer()->get(BoardLedgerRead::class);
        self::assertInstanceOf(BoardLedgerRead::class, $read);

        return count([...$read->now()->events]);
    }

    // Calls of other work and account picks, because no card or banner shows them, so only the history grows and not what the board displays (#5268).
    private function givenAsMuchOlderHistoryOfCallsAndPicks(): void
    {
        $rows = $this->number('SELECT COUNT(*) FROM ledger_event');
        $this->position = 1;
        $this->at = new DateTimeImmutable('2026-12-18 08:00:00', new DateTimeZone('UTC'));

        for ($row = 0; $row < $rows; $row += 2) {
            $call = Uuid::v7()->toRfc4122();
            $this->append('usage_recorded', ['call' => $call, 'phase' => 'started', 'project' => 'widgets', 'tier' => 'standard', 'model' => 'model-a']);
            $this->append('account_picked', ['account' => 'account-a', 'call' => $call]);
        }

        self::assertGreaterThanOrEqual(2 * $rows, $this->number('SELECT COUNT(*) FROM ledger_event'));
    }

    private function round(int $change, int $number): void
    {
        $this->at = $this->at->modify('+1 minute');
        $round = Uuid::v7();
        $id = $round->toRfc4122();
        $address = 'https://github.com/acme/widgets/pull/'.$change;
        $judged = 1 === $number;
        $this->store($round, ['state' => $judged ? RoundState::Judged->value : RoundState::Collecting->value, 'change_ref' => $address, 'round_number' => $number]);
        $this->append('review_started', ['round' => $id, 'project' => 'widgets', 'reviewers' => 1, 'change' => $address, 'number' => $number, 'task' => 'Task '.$change]);
        $this->append('reviewer_started', ['round' => $id, 'reviewer' => $id.'-r1', 'role' => 'correctness', 'tier' => 'standard', 'model' => 'model-a'], $id);
        $this->append('verdict_received', ['round' => $id, 'reviewer' => $id.'-r1', 'role' => 'correctness', 'tier' => 'standard', 'decision' => 'changes', 'findings' => 0, 'mode' => 'live'], $id);
        $this->append('usage_recorded', ['call' => $id.'-c1', 'phase' => 'started', 'project' => 'widgets', 'tier' => 'standard', 'round' => $id, 'model' => 'model-a']);

        if ($judged) {
            $this->append('judge_done', ['round' => $id, 'act' => [], 'follow_ups' => [], 'findings' => [], 'dropped' => [], 'fallback' => false]);
        }
    }

    /**
     * @param list<string> $parameters
     */
    private function number(string $sql, array $parameters = []): int
    {
        $number = $this->connection->fetchOne($sql, $parameters);

        return is_numeric($number) ? (int) $number : 0;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function append(string $kind, array $payload, ?string $subject = null): void
    {
        $this->connection->insert('ledger_event', ['id' => Uuid::v7(), 'kind' => $kind, 'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), 'recorded_at' => $this->at, 'subject' => $subject, 'position' => $this->position++], ['id' => 'uuid', 'recorded_at' => 'utc_datetime_immutable']);
    }

    // Filled from the schema, because a column a later migration adds would otherwise fail this test's insert instead of testing the board.
    /**
     * @param array<string, int|string> $row
     */
    private function store(Uuid $round, array $row): void
    {
        $row += ['id' => $round, 'project' => 'widgets', 'checkout_root' => '/checkouts/widgets', 'task' => 'Task', 'diff' => str_repeat(self::DIFF, 100)];

        foreach ($this->connection->createSchemaManager()->introspectTableColumnsByUnquotedName('review_round') as $column) {
            // The identifier's value, because toString() quotes a keyword such as state, which would then be added a second time.
            $name = $column->getObjectName()->getIdentifier()->getValue();

            if (!array_key_exists($name, $row) && $column->getNotnull() && null === $column->getDefault()) {
                $row[$name] = in_array($column->getTypeName(), ['integer', 'smallint', 'bigint', 'boolean'], true) ? 0 : '';
            }
        }

        $this->connection->insert('review_round', $row, ['id' => 'uuid']);
    }
}
