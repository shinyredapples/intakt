<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviewPages;
use Intakt\Core\Dashboard\UseCase\ShowBoard\ShowBoardController;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Kernel;
use Symfony\Bridge\Doctrine\DataCollector\DoctrineDataCollector;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Profiler\Profiler;
use Symfony\Component\Uid\Uuid;

// Seeds a scratch install with a large ledger and stored rounds with large diffs, then requests the board and reports its time and the review queries it ran, so the board's reads can be measured before and after a change on the same data. Run it in a development install (APP_ENV=dev) whose database is migrated, for example through bin/instance.
require dirname(__DIR__, 3).'/vendor/autoload.php';

const CHANGES = 100;
const ROUNDS_PER_CHANGE = 2;
const REVIEWERS = 5;
const CALLS_PER_ROUND = 18;
const DIFF_BYTES = 256 * 1024;
const RUNS = 3;

new Dotenv()->bootEnv(dirname(__DIR__, 3).'/.env');

$kernel = new Kernel('dev', false);
$kernel->boot();
$doctrine = $kernel->getContainer()->get('doctrine');
assert($doctrine instanceof ManagerRegistry);
$connection = $doctrine->getConnection();
assert($connection instanceof Connection);

if (0 === (int) $connection->fetchOne('SELECT COUNT(*) FROM ledger_event')) {
    seed($connection);
}

printf("events %d, stored rounds %d, diff bytes %d\n", $connection->fetchOne('SELECT COUNT(*) FROM ledger_event'), $connection->fetchOne('SELECT COUNT(*) FROM review_round'), $connection->fetchOne('SELECT SUM(LENGTH(diff)) FROM review_round'));

$times = [];
$queries = [];

// The first request warms the container's caches, so it is left out of the times.
for ($run = 0; $run <= RUNS; ++$run) {
    $kernel->getContainer()->get('doctrine')->getManager()->clear();
    // On the dashboard's own address, because the board refuses any other host.
    $request = Request::create('http://localhost:'.$_SERVER['DASHBOARD_PORT'].'/?board');
    // In memory, because this script has already printed and PHP's own session refuses to start after output.
    $request->setSession(new Session(new MockArraySessionStorage()));
    $started = hrtime(true);
    $response = $kernel->handle($request);
    $elapsed = (hrtime(true) - $started) / 1e6;
    $kernel->terminate($request, $response);

    if (0 === $run) {
        continue;
    }

    $times[] = $elapsed;
    $profiler = $kernel->getContainer()->get('profiler');
    assert($profiler instanceof Profiler);
    $collector = $profiler->loadProfileFromResponse($response)?->getCollector('db');
    assert($collector instanceof DoctrineDataCollector);
    $queries = $collector->getQueries()['default'] ?? [];
    printf("run %d: status %d, %.0f ms\n", $run, $response->getStatusCode(), $elapsed);
}

sort($times);
printf("median %.0f ms over %d runs\n", $times[intdiv(count($times), 2)], count($times));

$review = array_values(array_filter($queries, static fn (array $query): bool => str_contains((string) $query['sql'], 'review_round')));
$diffs = array_filter($review, static fn (array $query): bool => 1 === preg_match('/\bdiff\b/', (string) $query['sql']));
printf("queries %d, on review_round %d (%.1f ms), selecting diff %d\n", count($queries), count($review), array_sum(array_column($review, 'executionMS')) * 1000, count($diffs));

foreach (array_unique(array_map(static fn (array $query): string => (string) $query['sql'], $review)) as $sql) {
    echo '  ', $sql, "\n";
}

// Through the board controller's own collaborators, read by reflection, because they are private services a script cannot fetch, and the whole request hides the review read among the page's other reads.
$controller = $kernel->getContainer()->get(ShowBoardController::class);
assert($controller instanceof ShowBoardController);
$ledger = new ReflectionProperty($controller, 'ledger')->getValue($controller);
$pages = new ReflectionProperty($controller, 'reviewPages')->getValue($controller);
assert($ledger instanceof Ledger && $pages instanceof LedgerReviewPages);
$events = $ledger->readInOrder();
printf("ledger read %.0f ms\n", median(static fn () => $ledger->readInOrder()));

// The card read first, so a warmer process cannot favor it.
if (method_exists($pages, 'cardBoardOf')) {
    printf("card reviews %.0f ms\n", median(static fn () => $pages->cardBoardOf($events)));
}

printf("full reviews %.0f ms\n", median(static fn () => $pages->boardOf($events)));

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

function seed(Connection $connection): void
{
    $at = new DateTimeImmutable('2026-12-01 08:00:00', new DateTimeZone('UTC'));
    $diff = str_repeat("+ a line of the change under review\n", intdiv(DIFF_BYTES, 36));
    $connection->beginTransaction();

    for ($change = 1; $change <= CHANGES; ++$change) {
        for ($number = 1; $number <= ROUNDS_PER_CHANGE; ++$number) {
            $at = $at->modify('+1 minute');
            // The last round of every tenth change stays unjudged, so In review holds cards too.
            seedRound($connection, $change, $number, $at, $diff, 0 !== $change % 10 || ROUNDS_PER_CHANGE !== $number);
        }
    }

    $connection->commit();
}

function seedRound(Connection $connection, int $change, int $number, DateTimeImmutable $at, string $diff, bool $judged): void
{
    $round = Uuid::v7();
    $id = $round->toRfc4122();
    $address = 'https://github.com/acme/widgets/pull/'.$change;
    storeRound($connection, $round, $address, $number, $diff, $judged);
    append($connection, 'review_started', ['round' => $id, 'project' => 'widgets', 'reviewers' => REVIEWERS, 'change' => $address, 'number' => $number, 'task' => 'Task '.$change, 'repository' => '/repos/widgets', 'base' => 'main', 'quorum' => 'majority'], $at);

    for ($reviewer = 1; $reviewer <= REVIEWERS; ++$reviewer) {
        $row = ['round' => $id, 'reviewer' => $id.'-r'.$reviewer, 'role' => 'correctness', 'tier' => 'standard'];
        append($connection, 'reviewer_started', $row + ['model' => 'model-a'], $at, $id);
        append($connection, 'reviewer_findings_recorded', ['round' => $id, 'reviewer' => $row['reviewer'], 'findings' => ['F1', 'F2'], 'severities' => ['F1' => 'P2', 'F2' => 'P3']], $at);
        append($connection, 'verdict_received', $row + ['decision' => 'changes', 'findings' => 2, 'mode' => 'live'], $at);
    }

    for ($call = 1; $call <= CALLS_PER_ROUND; ++$call) {
        $callId = Uuid::v7()->toRfc4122();
        append($connection, 'usage_recorded', ['call' => $callId, 'phase' => 'started', 'project' => 'widgets', 'tier' => 'standard', 'round' => $id, 'model' => 'model-a'], $at);
        append($connection, 'usage_recorded', ['call' => $callId, 'phase' => 'settled', 'usages' => [['model' => 'model-a', 'prompt' => 4000, 'completion' => 600, 'total' => 4600]]], $at);
    }

    if ($judged) {
        $finding = static fn (string $finding): array => ['id' => $finding, 'severity' => 'P2', 'text' => 'The total drops the last item in `sum($items)`.', 'merged' => [], 'file' => 'src/Total.php', 'line' => 7];
        append($connection, 'judge_done', ['round' => $id, 'act' => ['F1'], 'follow_ups' => ['F2'], 'findings' => [$finding('F1'), $finding('F2')], 'dropped' => [], 'fallback' => false], $at);
    }
}

function storeRound(Connection $connection, Uuid $round, string $address, int $number, string $diff, bool $judged): void
{
    $row = ['id' => $round, 'project' => 'widgets', 'checkout_root' => '/checkouts/widgets', 'task' => 'Task', 'diff' => $diff, 'state' => $judged ? 'judged' : 'reviewing', 'change_ref' => $address, 'round_number' => $number];

    // Every other column of the stored round, whose migrations add one now and then, gets an empty value of its type when it has no default.
    foreach ($connection->createSchemaManager()->introspectTableColumnsByUnquotedName('review_round') as $column) {
        $name = $column->getObjectName()->toString();

        if (!array_key_exists($name, $row) && $column->getNotnull() && null === $column->getDefault()) {
            $row[$name] = 'INTEGER' === $column->getType()->getBindingType()->name ? 0 : '';
        }
    }

    $connection->insert('review_round', $row, ['id' => 'uuid']);
}

/**
 * @param array<string, mixed> $payload
 */
function append(Connection $connection, string $kind, array $payload, DateTimeImmutable $at, ?string $subject = null): void
{
    $connection->insert('ledger_event', ['id' => Uuid::v7(), 'kind' => $kind, 'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), 'recorded_at' => $at, 'subject' => $subject], ['id' => 'uuid', 'recorded_at' => 'utc_datetime_immutable']);
}
