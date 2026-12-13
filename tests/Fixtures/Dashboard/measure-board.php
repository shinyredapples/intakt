<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Intakt\Core\Dashboard\Domain\BoardColumn;
use Intakt\Core\Dashboard\Infrastructure\HeadBannerLines;
use Intakt\Core\Dashboard\Infrastructure\LedgerFailingHeads;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviewPages;
use Intakt\Core\Dashboard\Infrastructure\LedgerWaitingHeads;
use Intakt\Core\Dashboard\Infrastructure\WatcherLines;
use Intakt\Core\Dashboard\UseCase\ShowBoard\ShowBoardController;
use Intakt\Core\Ledger\Contract\BoardLedger;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Watcher\Contract\WatcherLineSubject;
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

// Seeds a scratch install with a large ledger and stored rounds with large diffs, then requests the board and reports its time and the review queries it ran, so the board's reads can be measured before and after a change on the same data. Run it in a development install (APP_ENV=dev) whose database is migrated, for example through bin/instance.
require dirname(__DIR__, 3).'/vendor/autoload.php';

const CHANGES = 100;
const ROUNDS_PER_CHANGE = 2;
const REVIEWERS = 5;
const CALLS_PER_ROUND = 18;
const DIFF_BYTES = 256 * 1024;
const RUNS = 3;
// More than one run per task, because the build state check shows that old runs add no build row to the board's read.
const BUILD_RUNS = 200;
const QUIET_PROJECT = 'gadgets';
// More than one page, so the quieter project has a next page to follow.
const QUIET_CHANGES = 14;
// Five watcher lines each, so the head banners are measured over 10,000 watcher lines on top of the board's own ledger.
const WATCHED_CHANGES = 2000;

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

printf("events %d, stored rounds %d, diff bytes %d\n", $seed->number('SELECT COUNT(*) FROM ledger_event'), $seed->number('SELECT COUNT(*) FROM review_round'), $seed->number('SELECT SUM(LENGTH(diff)) FROM review_round'));

$port = $_SERVER['DASHBOARD_PORT'] ?? null;

if (!is_string($port) && !is_int($port)) {
    throw new RuntimeException('DASHBOARD_PORT is not set, so the board, which refuses any other host, cannot be requested.');
}

$times = [];
$queries = [];

// The first request warms the container's caches, so it is left out of the times.
for ($run = 0; $run <= RUNS; ++$run) {
    $container->get('doctrine')->getManager()->clear();
    $request = Request::create('http://localhost:'.$port.'/?board');
    // In memory, because this script has already printed and PHP's own session refuses to start after output.
    $request->setSession(new Session(new MockArraySessionStorage()));
    $started = hrtime(true);
    $response = $kernel->handle($request);
    $elapsed = (hrtime(true) - $started) / 1e6;
    $kernel->terminate($request, $response);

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
$pages = new ReflectionProperty($controller, 'reviewPages')->getValue($controller);
assert($pages instanceof LedgerReviewPages);
$ledger = new ReflectionProperty($pages, 'ledger')->getValue($pages);
assert($ledger instanceof Ledger);
$events = $ledger->readInOrder();
printf("ledger read %.0f ms\n", median(static fn (): mixed => $ledger->readInOrder()));
// The card read first, so a warmer process cannot favor it.
printf("card reviews %.0f ms\n", median(static fn (): mixed => $pages->cardBoardOf($events)));
printf("full reviews %.0f ms\n", median(static fn (): mixed => $pages->boardOf($events)));
$board = $pages->cardBoardOf($events);
$done = $board->pageOf(BoardColumn::Done);
printf("Done page %d of %d cards, %.1f ms for every column's page\n", count($done->cards), $done->count, median(static fn (): mixed => array_map($board->pageOf(...), BoardColumn::cases())));

// Opt-in and after the measurement: a quieter project whose reviews are all older than the busy one's, then its first and next board pages as the browser gets them. Rolled back, so a later measurement on the same install reads the same data as this one.
if (in_array('--verify-project-pages', (array) ($_SERVER['argv'] ?? []), true)) {
    $connection->beginTransaction();

    try {
        $seed->quieterProject();
        $first = shownDoneColumn($kernel, 'http://localhost:'.$port.'/?board=1&project='.QUIET_PROJECT);
        printf("%s first page: %s\n", QUIET_PROJECT, $first['summary']);
        $next = shownDoneColumn($kernel, 'http://localhost:'.$port.$first['next']);
        printf("%s next page: %s\n", QUIET_PROJECT, $next['summary']);
    } finally {
        $connection->rollBack();
    }
}

// Opt-in and after the measurement, so the default run keeps its baseline: active and ended tasks, then many more old steps of the same tasks. The board's build read must not grow with them. Rolled back, so a later measurement reads the same data.
if (in_array('--verify-build-state', (array) ($_SERVER['argv'] ?? []), true)) {
    $connection->beginTransaction();

    try {
        $builds = new BuildSeed($ledger);
        $reading = new BuildReading($ledger, $pages, $kernel, 'http://localhost:'.$port.'/?board', $connection);
        $builds->tasks(0, 1);
        printf("build state with %d runs per task: %s\n", 1, $reading->describe());
        $builds->tasks(1, BUILD_RUNS);
        printf("build state with %d runs per task: %s\n", 1 + BUILD_RUNS, $reading->describe());
        printf("%s\n", $reading->request());
    } finally {
        $connection->rollBack();
    }
}

// Opt-in and after the measurement: settled watcher history of many pull requests and three that show a banner now, then the failure and fetch-wait banner reads over the whole ledger, as before #5020, and over the lines HeadBannerLines keeps, as the board reads them now. Rolled back, so the other measurements keep their baseline.
if (in_array('--measure-head-banners', (array) ($_SERVER['argv'] ?? []), true)) {
    $connection->beginTransaction();

    try {
        $seed->headHistory();
        measureHeadBanners($controller, $ledger->readInOrder());
        $request = Request::create('http://localhost:'.$port.'/?board');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        $banners = new Crawler((string) $response->getContent())->filter('.banner p')->each(static fn (Crawler $banner): string => $banner->text());
        printf("board status %d, banners:\n  %s\n", $response->getStatusCode(), implode("\n  ", $banners));
    } finally {
        $connection->rollBack();
    }
}

function measureHeadBanners(ShowBoardController $controller, RecordedEvents $events): void
{
    $failing = new ReflectionProperty($controller, 'failingHeads')->getValue($controller);
    $waiting = new ReflectionProperty($controller, 'waitingHeads')->getValue($controller);
    $lines = new ReflectionProperty($controller, 'headBannerLines')->getValue($controller);
    assert($failing instanceof LedgerFailingHeads && $waiting instanceof LedgerWaitingHeads && $lines instanceof HeadBannerLines);
    $kept = $lines->of($events);
    $watched = count(array_filter([...$events], static fn (RecordedEvent $recorded): bool => in_array($recorded->event->kind, WatcherLines::ALL, true)));
    printf("events %d, watcher lines %d, lines the banners read now %d (%.1f ms to pick them)\n", count([...$events]), $watched, count([...$kept]), median(static fn (): mixed => $lines->of($events)));
    printf("failing heads: whole ledger %.1f ms, %d banners; picked lines %.2f ms, %d banners, same: %s\n", median(static fn (): mixed => $failing->in($events)), count($failing->in($events)), median(static fn (): mixed => $failing->in($kept)), count($failing->in($kept)), serialize($failing->in($events)) === serialize($failing->in($kept)) ? 'yes' : 'no');
    printf("fetch waits: whole ledger %.1f ms, %d banners; picked lines %.2f ms, %d banners, same: %s\n", median(static fn (): mixed => $waiting->notFetchedIn($events)), count($waiting->notFetchedIn($events)), median(static fn (): mixed => $waiting->notFetchedIn($kept)), count($waiting->notFetchedIn($kept)), serialize($waiting->notFetchedIn($events)) === serialize($waiting->notFetchedIn($kept)) ? 'yes' : 'no');
}

/**
 * @return array{summary: string, next: string}
 */
// Only the cards and links not marked off the page, because those are what the project filter shows for the linked project.
function shownDoneColumn(Kernel $kernel, string $address): array
{
    $request = Request::create($address);
    $request->setSession(new Session(new MockArraySessionStorage()));
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    $column = new Crawler((string) $response->getContent())->filter('#col-done');
    $cards = $column->filter('.col-cards > article:not([data-off-page])')->each(static fn (Crawler $card): string => $card->attr('data-project').' '.$card->filter('.title')->text());
    $links = $column->filter('.col-cards > a.more-link:not([data-off-page])')->each(static fn (Crawler $link): array => [$link->text(), (string) $link->attr('href')]);
    $more = array_values(array_filter($links, static fn (array $link): bool => str_ends_with($link[0], ' more')));

    return [
        'summary' => sprintf('status %d, count %s, %d cards shown (%s ... %s), links %s', $response->getStatusCode(), $column->filter('.col-head .count')->text(), count($cards), $cards[0] ?? '-', array_last($cards) ?? '-', implode('; ', array_map(static fn (array $link): string => $link[0].' -> '.$link[1], $links))),
        'next' => $more[0][1] ?? '/?board=1',
    ];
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
    private const array FAILURE = ['cause' => 'RuntimeException: commit a not fetched', 'failures' => 4, 'retry_at' => '2026-12-01T09:00:00+00:00'];

    private DateTimeImmutable $at;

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

    // A day before the busy project's first round, so the first Done page across every project holds none of these.
    public function quieterProject(): void
    {
        $this->at = new DateTimeImmutable('2026-11-30 08:00:00', new DateTimeZone('UTC'));

        for ($change = 1; $change <= QUIET_CHANGES; ++$change) {
            $this->at = $this->at->modify('+1 minute');
            $id = Uuid::v7()->toRfc4122();
            $this->append('review_started', ['round' => $id, 'project' => QUIET_PROJECT, 'reviewers' => REVIEWERS, 'change' => 'https://github.com/acme/'.QUIET_PROJECT.'/pull/'.$change, 'number' => 1, 'task' => 'Quiet task '.$change]);
            $this->append('judge_done', ['round' => $id, 'act' => [], 'follow_ups' => [], 'findings' => [], 'dropped' => [], 'fallback' => false]);
        }
    }

    // Settled history that shows no banner beside one of each banner, so the picked lines can be compared with the whole ledger; every third settled pull request has no subject, as lines written before 2026-12-10 have none.
    public function headHistory(): void
    {
        for ($change = 1001; $change <= 1000 + WATCHED_CHANGES; ++$change) {
            $about = ['project' => 'widgets', 'change' => (string) $change, 'head' => 'a'];
            $subject = 0 === $change % 3 ? null : WatcherLineSubject::of('widgets', (string) $change);
            $this->watcherLine('head_pending', $about + ['cause' => 'head_not_fetched', 'read_again_at' => '2026-12-01T09:00:00+00:00'], $subject);
            $this->watcherLine('head_failed', $about + self::FAILURE, $subject);
            $this->watcherLine('head_handed_over', $about + self::FAILURE, $subject);
            $this->watcherLine('head_red', $about + ['read_again_at' => null], $subject);
            $this->watcherLine(0 === $change % 2 ? 'round_queued' : 'head_forgotten', $about + ['round' => Uuid::v7()->toRfc4122()], $subject);
        }

        $this->watcherLine('head_handed_over', ['project' => 'widgets', 'change' => '1', 'head' => 'a'] + self::FAILURE, WatcherLineSubject::of('widgets', '1'));
        $this->watcherLine('head_pending', ['project' => 'widgets', 'change' => '1', 'head' => 'a', 'read_again_at' => '2026-12-01T09:00:00+00:00'], WatcherLineSubject::of('widgets', '1'));
        $this->watcherLine('head_failed', ['project' => 'widgets', 'change' => '1', 'head' => 'a'] + self::FAILURE, WatcherLineSubject::of('widgets', '1'));
        $this->watcherLine('head_failed', ['project' => 'widgets', 'change' => '2', 'head' => 'a'] + self::FAILURE, WatcherLineSubject::of('widgets', '2'));
        $this->watcherLine('head_pending', ['project' => 'widgets', 'change' => '3', 'head' => 'a', 'cause' => 'head_not_fetched', 'read_again_at' => '2026-12-01T09:00:00+00:00'], WatcherLineSubject::of('widgets', '3'));
        $this->watcherLine('head_pending', ['project' => 'widgets', 'change' => '3', 'head' => 'a', 'cause' => 'head_not_fetched', 'read_again_at' => '2026-12-01T09:05:00+00:00'], WatcherLineSubject::of('widgets', '3'));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function watcherLine(string $kind, array $payload, ?string $subject): void
    {
        $this->at = $this->at->modify('+1 minute');
        $this->append($kind, $payload, $subject);
    }

    // The last round of every tenth change stays unjudged, so In review holds cards too.
    private function round(int $change, int $number): void
    {
        $this->at = $this->at->modify('+1 minute');
        $judged = 0 !== $change % 10 || ROUNDS_PER_CHANGE !== $number;
        $round = Uuid::v7();
        $id = $round->toRfc4122();
        $address = 'https://github.com/acme/widgets/pull/'.$change;
        $this->store($round, ['state' => $judged ? 'judged' : 'collecting', 'change_ref' => $address, 'round_number' => $number]);
        $this->append('review_started', ['round' => $id, 'project' => 'widgets', 'reviewers' => REVIEWERS, 'change' => $address, 'number' => $number, 'task' => 'Task '.$change, 'repository' => '/repos/widgets', 'base' => 'main', 'quorum' => 'majority']);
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
        $row += ['id' => $round, 'project' => 'widgets', 'checkout_root' => '/checkouts/widgets', 'task' => 'Task', 'diff' => $this->diff];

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
            $this->append('usage_recorded', ['call' => $callId, 'phase' => 'started', 'project' => 'widgets', 'tier' => 'standard', 'round' => $id, 'model' => 'model-a']);
            $this->append('usage_recorded', ['call' => $callId, 'phase' => 'settled', 'usages' => [['model' => 'model-a', 'prompt' => 4000, 'completion' => 600, 'total' => 4600]]]);
        }
    }
}

// Written through the ledger, so the step that shows each task is kept as on a running install: one task in flight of the busy project, and one ended task each of it and of a project with no review.
final readonly class BuildSeed
{
    private const array STEPS = ['task', 'mirror', 'clone', 'build_job', 'hand_back_check', 'pre_push_check', 'push', 'pull_request'];

    // The widgets task stops before its pull request step because it is the one in flight, and the other two end.
    private const array TASKS = ['widgets' => ['9001', 7], 'gadgets' => ['9002', 8], 'sprockets' => ['9003', 8]];

    public function __construct(private Ledger $ledger)
    {
    }

    public function tasks(int $from, int $runs): void
    {
        for ($run = $from; $run < $from + $runs; ++$run) {
            foreach (self::TASKS as $project => [$task, $steps]) {
                for ($step = 0; $step < $steps; ++$step) {
                    $this->append(['project' => $project, 'task' => $task, 'step' => self::STEPS[$step], 'outcome' => 'passed', 'run' => sprintf('f1d0e2c4-5b6a-4c8d-9e0f-%012d', $run + 1)]);
                }
            }
        }
    }

    /**
     * @param array<string, string> $payload
     */
    private function append(array $payload): void
    {
        // The build names the step after a push, because a push without that name ends a run recorded before the pull request step existed.
        $payload += 'push' === $payload['step'] ? ['next' => 'pull_request'] : [];

        if (!$this->ledger->append(new LedgerEvent(LedgerEventKind::BuildStepEnded, json_encode($payload, JSON_THROW_ON_ERROR)))->id instanceof Uuid) {
            throw new RuntimeException('A build step was not stored.');
        }
    }
}

final readonly class BuildReading
{
    public function __construct(
        private Ledger $ledger,
        private LedgerReviewPages $pages,
        private Kernel $kernel,
        private string $address,
        private Connection $connection,
    ) {
    }

    // Before is the read the board took until #4834 (every row), after is the one it takes now, on the same rows; the stored rows are counted in SQL, apart from both reads.
    public function describe(): string
    {
        assert($this->ledger instanceof BoardLedger);
        $before = $this->ledger->readInOrder();
        $after = $this->ledger->readForBoard();
        $board = $this->pages->cardBoardOf($after);

        return sprintf(
            "events stored %d, build rows stored %d\n  before: build rows read %d, read %.0f ms, cards and build state %.0f ms, working now %d\n  after:  build rows read %d, read %.0f ms, cards and build state %.0f ms, working now %d, projects at rest %s",
            $this->connection->fetchOne('SELECT COUNT(*) FROM ledger_event'),
            $this->connection->fetchOne('SELECT COUNT(*) FROM ledger_event WHERE kind = ?', [LedgerEventKind::BuildStepEnded->value]),
            $this->buildRowsIn($before),
            median(fn (): mixed => $this->ledger->readInOrder()),
            median(fn (): mixed => $this->pages->cardBoardOf($before)),
            count($this->pages->cardBoardOf($before)->workingNow()),
            $this->buildRowsIn($after),
            median(fn (): mixed => $this->ledger instanceof BoardLedger ? $this->ledger->readForBoard() : null),
            median(fn (): mixed => $this->pages->cardBoardOf($after)),
            count($board->workingNow()),
            implode(',', $board->idleProjects()),
        );
    }

    // Last, because the kernel resets its services after the request, and with them the connection that holds the seeded rows.
    public function request(): string
    {
        $request = Request::create($this->address);
        $request->setSession(new Session(new MockArraySessionStorage()));
        $started = hrtime(true);
        $response = $this->kernel->handle($request);
        $elapsed = (hrtime(true) - $started) / 1e6;
        $this->kernel->terminate($request, $response);

        return sprintf('board request %.0f ms (status %d)', $elapsed, $response->getStatusCode());
    }

    private function buildRowsIn(RecordedEvents $events): int
    {
        return count(array_filter([...$events], static fn (RecordedEvent $recorded): bool => LedgerEventKind::BuildStepEnded === $recorded->event->kind));
    }
}
