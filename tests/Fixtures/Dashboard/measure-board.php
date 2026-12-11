<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviewPages;
use Intakt\Core\Dashboard\UseCase\ShowBoard\ShowBoardController;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Kernel;
use Symfony\Bridge\Doctrine\DataCollector\DoctrineDataCollector;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Profiler\Profiler;
use Symfony\Component\Uid\Uuid;

// Seeds a scratch install with a large ledger and stored rounds with large diffs, then requests the board and reports its time and the review queries it ran, so the board's reads can be measured before and after a change on the same data. Run it in a development install (APP_ENV=dev) whose database is migrated, for example through bin/instance. With --paging it also seeds a quieter project whose reviews are all older than the busy one's, and requests that project's first and next page of Done the way the board's links do.
require dirname(__DIR__, 3).'/vendor/autoload.php';

const CHANGES = 100;
const ROUNDS_PER_CHANGE = 2;
const REVIEWERS = 5;
const CALLS_PER_ROUND = 18;
const DIFF_BYTES = 256 * 1024;
const RUNS = 3;
const QUIET_PROJECT = 'gadgets';
const QUIET_CHANGES = 15;

new Dotenv()->bootEnv(dirname(__DIR__, 3).'/.env');

$kernel = new Kernel('dev', false);
$kernel->boot();
$container = $kernel->getContainer();
$connection = $container->get('doctrine')->getConnection();
assert($connection instanceof Connection);
$seed = new LedgerSeed($connection, str_repeat("+ a line of the change under review\n", intdiv(DIFF_BYTES, 36)));

if (0 === $seed->number('SELECT COUNT(*) FROM ledger_event')) {
    // Seeding writes synthetic reviews, so it needs the caller to say the database is a scratch one.
    if ('1' !== ($_SERVER['MEASURE_BOARD_SEED'] ?? null)) {
        throw new RuntimeException('The ledger is empty. Set MEASURE_BOARD_SEED=1 to seed it, only on a scratch database (for example the one bin/instance creates).');
    }

    $seed->all();
}

$arguments = $_SERVER['argv'] ?? [];
$paging = is_array($arguments) && in_array('--paging', $arguments, true);

if ($paging && 0 === $seed->number("SELECT COUNT(*) FROM review_round WHERE project = '".QUIET_PROJECT."'")) {
    $seed->quietProject();
}

printf("events %d, stored rounds %d, diff bytes %d\n", $seed->number('SELECT COUNT(*) FROM ledger_event'), $seed->number('SELECT COUNT(*) FROM review_round'), $seed->number('SELECT SUM(LENGTH(diff)) FROM review_round'));

$port = $_SERVER['DASHBOARD_PORT'] ?? null;

if (!is_string($port) && !is_int($port)) {
    throw new RuntimeException('DASHBOARD_PORT is not set, so the board, which refuses any other host, cannot be requested.');
}

$times = [];
$queries = [];

// The first request warms the container's caches, so it is left out of the times.
for ($run = 0; $run <= RUNS; ++$run) {
    $started = hrtime(true);
    $response = boardAt($kernel, 'http://localhost:'.$port.'/?board');
    $elapsed = (hrtime(true) - $started) / 1e6;

    if (0 < $run) {
        $times[] = $elapsed;
        $queries = queriesOf($container->get('profiler'), $response);
        printf("run %d: status %d, %.0f ms\n", $run, $response->getStatusCode(), $elapsed);
    }
}

sort($times);
printf("median %.0f ms over %d runs\n", $times[intdiv(count($times), 2)], count($times));

$review = array_filter($queries, static fn (array $query): bool => str_contains($query[0], 'review_round'));
$diffs = array_filter($review, static fn (array $query): bool => 1 === preg_match('/\bdiff\b/', $query[0]));
printf("queries %d, on review_round %d (%.1f ms), selecting diff %d\n", count($queries), count($review), array_sum(array_column($review, 1)), count($diffs));

foreach (array_unique(array_column($review, 0)) as $sql) {
    echo '  ', $sql, "\n";
}

// Through the board controller's own collaborators, read by reflection, because they are private services a script cannot fetch, and the whole request hides the review read among the page's other reads.
$controller = $container->get(ShowBoardController::class);
$ledger = new ReflectionProperty($controller, 'ledger')->getValue($controller);
$pages = new ReflectionProperty($controller, 'reviewPages')->getValue($controller);
assert($ledger instanceof Ledger && $pages instanceof LedgerReviewPages);
$events = $ledger->readInOrder();
printf("ledger read %.0f ms\n", median(static fn (): mixed => $ledger->readInOrder()));
// The card read first, so a warmer process cannot favor it.
printf("card reviews %.0f ms\n", median(static fn (): mixed => $pages->cardBoardOf($events)));
printf("full reviews %.0f ms\n", median(static fn (): mixed => $pages->boardOf($events)));

if ($paging) {
    $first = 'http://localhost:'.$port.'/?project='.QUIET_PROJECT;
    $next = showDone($first, boardAt($kernel, $first));

    if (null !== $next) {
        showDone($next, boardAt($kernel, 'http://localhost:'.$port.$next));
    }
}

// In memory, because this script has already printed and PHP's own session refuses to start after output.
function boardAt(Kernel $kernel, string $address): Response
{
    $kernel->getContainer()->get('doctrine')->getManager()->clear();
    $request = Request::create($address);
    $request->setSession(new Session(new MockArraySessionStorage()));
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);

    return $response;
}

// Without what is marked off the page, because a script runs no browser and so no project filter; the Show more address it returns lets the caller follow the link as a reader would.
function showDone(string $address, Response $response): ?string
{
    $done = new Crawler((string) $response->getContent())->filter('#col-done');
    printf("GET %s: status %d, Done count %s\n", $address, $response->getStatusCode(), $done->filter('.col-head .count')->text());
    printf("  cards %s\n", implode(' ', $done->filter('.col-cards > article:not([data-off-page]) .top .num')->each(static fn (Crawler $number): string => basename($number->text()))));
    $links = $done->filter('.col-cards > a.more-link:not([data-off-page])');
    $links->each(static fn (Crawler $link): int => printf("  link \"%s\" %s\n", $link->text(), $link->attr('href')));
    $more = $links->reduce(static fn (Crawler $link): bool => str_ends_with($link->text(), 'more'));

    return 0 < $more->count() ? $more->attr('href') : null;
}

/**
 * @return list<array{string, float}>
 */
function queriesOf(Profiler $profiler, Response $response): array
{
    $collector = $profiler->loadProfileFromResponse($response)?->getCollector('db');
    $logged = $collector instanceof DoctrineDataCollector ? $collector->getQueries()['default'] ?? [] : [];

    return array_values(array_filter(array_map(queryOf(...), is_array($logged) ? array_values($logged) : [])));
}

/**
 * @return array{string, float}|null
 */
// Null for a logged entry without its SQL, because the profile is read untyped and such an entry cannot be counted.
function queryOf(mixed $query): ?array
{
    if (!is_array($query) || !is_string($query['sql'] ?? null)) {
        return null;
    }

    return [$query['sql'], is_numeric($query['executionMS'] ?? null) ? 1000 * (float) $query['executionMS'] : 0.0];
}

function median(Closure $read): float
{
    $times = [];

    for ($run = 0; $run < RUNS; ++$run) {
        $started = hrtime(true);
        $read();
        $times[] = (hrtime(true) - $started) / 1e6;
    }

    sort($times);

    return $times[intdiv(count($times), 2)];
}

// Holds the time the next rows are recorded at, because every row of a round shares its round's minute and each round is a minute after the last.
final class LedgerSeed
{
    private DateTimeImmutable $at;

    private string $project = 'widgets';

    public function __construct(
        private readonly Connection $connection,
        private readonly string $diff,
    ) {
        $this->at = new DateTimeImmutable('2026-12-01 08:00:00', new DateTimeZone('UTC'));
    }

    public function number(string $sql): int
    {
        $number = $this->connection->fetchOne($sql);

        return is_numeric($number) ? (int) $number : 0;
    }

    public function all(): void
    {
        $this->connection->beginTransaction();

        for ($change = 1; $change <= CHANGES; ++$change) {
            for ($number = 1; $number <= ROUNDS_PER_CHANGE; ++$number) {
                $this->round($change, $number);
            }
        }

        $this->connection->commit();
    }

    // A month before the busy project's rounds and one judged round per change, so its whole Done column is older than the busy project's first page.
    public function quietProject(): void
    {
        $this->project = QUIET_PROJECT;
        $this->at = new DateTimeImmutable('2026-11-01 08:00:00', new DateTimeZone('UTC'));
        $this->connection->beginTransaction();

        for ($change = 1; $change <= QUIET_CHANGES; ++$change) {
            $this->round($change, 1);
        }

        $this->connection->commit();
    }

    // The last round of every tenth change stays unjudged, so In review holds cards too.
    private function round(int $change, int $number): void
    {
        $this->at = $this->at->modify('+1 minute');
        $judged = 0 !== $change % 10 || ROUNDS_PER_CHANGE !== $number;
        $round = Uuid::v7();
        $id = $round->toRfc4122();
        $address = 'https://github.com/acme/'.$this->project.'/pull/'.$change;
        $this->store($round, ['state' => $judged ? 'judged' : 'reviewing', 'change_ref' => $address, 'round_number' => $number]);
        $this->append('review_started', ['round' => $id, 'project' => $this->project, 'reviewers' => REVIEWERS, 'change' => $address, 'number' => $number, 'task' => 'Task '.$change, 'repository' => '/repos/'.$this->project, 'base' => 'main', 'quorum' => 'majority']);
        $this->reviewers($id);
        $this->calls($id);

        if ($judged) {
            $finding = static fn (string $finding): array => ['id' => $finding, 'severity' => 'P2', 'text' => 'The total drops the last item in `sum($items)`.', 'merged' => [], 'file' => 'src/Total.php', 'line' => 7];
            $this->append('judge_done', ['round' => $id, 'act' => ['F1'], 'follow_ups' => ['F2'], 'findings' => [$finding('F1'), $finding('F2')], 'dropped' => [], 'fallback' => false]);
        }
    }

    /**
     * @param array<string, int|string> $row
     */
    // Every other column of the stored round gets an empty value of its type when it has no default, because the migrations add one now and then and an insert must fill each of them.
    private function store(Uuid $round, array $row): void
    {
        $row += ['id' => $round, 'project' => $this->project, 'checkout_root' => '/checkouts/'.$this->project, 'task' => 'Task', 'diff' => $this->diff];

        foreach ($this->connection->createSchemaManager()->introspectTableColumnsByUnquotedName('review_round') as $column) {
            $name = $column->getObjectName()->toString();

            if (!array_key_exists($name, $row) && $column->getNotnull() && null === $column->getDefault()) {
                $row[$name] = in_array($column->getTypeName(), ['integer', 'smallint', 'bigint', 'boolean'], true) ? 0 : '';
            }
        }

        $this->connection->insert('review_round', $row, ['id' => 'uuid']);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function append(string $kind, array $payload, ?string $subject = null): void
    {
        $this->connection->insert('ledger_event', ['id' => Uuid::v7(), 'kind' => $kind, 'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), 'recorded_at' => $this->at, 'subject' => $subject], ['id' => 'uuid', 'recorded_at' => 'utc_datetime_immutable']);
    }

    private function reviewers(string $id): void
    {
        for ($reviewer = 1; $reviewer <= REVIEWERS; ++$reviewer) {
            $row = ['round' => $id, 'reviewer' => $id.'-r'.$reviewer, 'role' => 'correctness', 'tier' => 'standard'];
            $this->append('reviewer_started', $row + ['model' => 'model-a'], $id);
            $this->append('reviewer_findings_recorded', ['round' => $id, 'reviewer' => $row['reviewer'], 'findings' => ['F1', 'F2'], 'severities' => ['F1' => 'P2', 'F2' => 'P3']]);
            $this->append('verdict_received', $row + ['decision' => 'changes', 'findings' => 2, 'mode' => 'live']);
        }
    }

    private function calls(string $id): void
    {
        for ($call = 1; $call <= CALLS_PER_ROUND; ++$call) {
            $callId = Uuid::v7()->toRfc4122();
            $this->append('usage_recorded', ['call' => $callId, 'phase' => 'started', 'project' => $this->project, 'tier' => 'standard', 'round' => $id, 'model' => 'model-a']);
            $this->append('usage_recorded', ['call' => $callId, 'phase' => 'settled', 'usages' => [['model' => 'model-a', 'prompt' => 4000, 'completion' => 600, 'total' => 4600]]]);
        }
    }
}
