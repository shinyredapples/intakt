<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Contract\BuildStepOutcome;
use Intakt\Core\Dashboard\Domain\Board;
use Intakt\Core\Dashboard\Domain\BoardColumn;
use Intakt\Core\Dashboard\Domain\BuildTask;
use Intakt\Core\Dashboard\Domain\Review;
use Intakt\Core\Dashboard\Domain\ReviewedRound;
use Intakt\Core\Dashboard\Infrastructure\BoardCardRows;
use Intakt\Core\Dashboard\Infrastructure\BoardLedgerRead;
use Intakt\Core\Dashboard\Infrastructure\CurrentBuildState;
use Intakt\Core\Dashboard\Infrastructure\CurrentBuildTasks;
use Intakt\Core\Dashboard\Infrastructure\HeadBannerLines;
use Intakt\Core\Dashboard\Infrastructure\LedgerFailingHeads;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviewPages;
use Intakt\Core\Dashboard\Infrastructure\LedgerWaitingHeads;
use Intakt\Core\Dashboard\Infrastructure\RoundPayloads;
use Intakt\Core\Dashboard\Infrastructure\WatcherLines;
use Intakt\Core\Dashboard\UseCase\ShowBoard\ShowBoardController;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Ledger\Contract\Subjects;
use Intakt\Core\Ledger\Infrastructure\DoctrineLedgerProjections;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Watcher\Contract\FailingMains;
use Intakt\Core\Watcher\Contract\WatcherLineSubject;
use Intakt\Kernel;
use Intakt\Tests\Support\DiffRead;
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
const QUIET_PROJECT = 'gadgets';
// More than one page, so the quieter project has a next page to follow.
const QUIET_CHANGES = 14;
// Five watcher lines each, so the head banners are measured over 10,000 watcher lines on top of the board's own ledger.
const WATCHED_CHANGES = 2000;
// Active build tasks, and as many ended ones, some failed and the rest through their pull request step, so the read is checked against both ways a run ends.
const BUILD_TASKS = 25;
// Older finished runs of every build task, light and heavy, so the build read is measured over a growing history with the same current state.
const OLD_BUILD_RUNS = [1, 40];
// Five boot lines each, so the boot banner is measured over 10,000 lines of main's boot history on top of the board's own ledger.
const BOOT_CYCLES = 2000;
// Above the default changes and the watcher history's pull requests, because an older review sharing a number with one of them would join its review and change the cards shown (#5268).
const OLDER_CHANGES_FROM = 10001;
// The rows the default history writes (a start, three rows a reviewer and two a call per round, and a judge call for each round but the unjudged last round of every tenth change), so --double-history doubles them.
const DEFAULT_ROWS = CHANGES * ROUNDS_PER_CHANGE * (2 + 3 * REVIEWERS + 2 * CALLS_PER_ROUND) - CHANGES / 10;

new Dotenv()->bootEnv(dirname(__DIR__, 3).'/.env');

$kernel = new Kernel('dev', false);
$kernel->boot();
$container = $kernel->getContainer();
$connection = $container->get('doctrine')->getConnection();
assert($connection instanceof Connection);
// SQLite only, because the opt-in modes roll back in an outer transaction, which the board refuses elsewhere (#5085).
if ([] !== array_filter((array) ($_SERVER['argv'] ?? []), static fn (mixed $mode): bool => is_string($mode) && str_starts_with($mode, '--')) && !$connection->getDatabasePlatform() instanceof SQLitePlatform) {
    throw new RuntimeException('The opt-in modes run on SQLite only.');
}
$seed = new LedgerSeed($connection, str_repeat("+ a line of the change under review\n", intdiv(DIFF_BYTES, 36)));

if (0 === $seed->number('SELECT COUNT(*) FROM ledger_event')) {
    // Seeding writes synthetic reviews, so it needs the caller to say the database is a scratch one.
    if ('1' !== ($_SERVER['MEASURE_BOARD_SEED'] ?? null)) {
        throw new RuntimeException('The ledger is empty. Set MEASURE_BOARD_SEED=1 to seed it, only on a scratch database (for example the one bin/instance creates).');
    }

    // Seeded first, so the older history holds the ledger's first positions as it would on an install that grew; older than every default round, so the board shows the same cards and the same reviews in progress (#5268). --double-history writes as many rows as the default history of work no card or banner shows (calls and account picks), so every column also keeps its count; --double-reviews writes as many judged reviews of other pull requests, which add cards to the later Done pages.
    if (in_array('--double-history', (array) ($_SERVER['argv'] ?? []), true)) {
        $seed->olderCalls();
    }

    if (in_array('--double-reviews', (array) ($_SERVER['argv'] ?? []), true)) {
        $seed->olderReviews();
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
$displayed = '';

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

    // Refused, so no figure of an error page is reported as the board's.
    if (!$response->isSuccessful()) {
        throw new RuntimeException(sprintf('The board answered %d.', $response->getStatusCode()));
    }

    if (0 < $run) {
        $times[] = $elapsed;
        $queries = queriesOf($container->get('profiler'), $response);
        $displayed = displayedLoad($response);
        printf("run %d: status %d, %.0f ms\n", $run, $response->getStatusCode(), $elapsed);
    }
}

sort($times);
printf("median %.0f ms over %d runs\n", $times[intdiv(count($times), 2)], count($times));
printf("displayed: %s\n", $displayed);

$review = array_filter($queries, static fn (array $query): bool => str_contains($query[0], 'review_round'));
$diffs = array_filter($queries, static fn (array $query): bool => DiffRead::isMadeBy($query[0]));
printf("queries %d, on review_round %d (%.1f ms), reading a diff %d\n", count($queries), count($review), array_sum(array_column($review, 1)), count($diffs));

foreach (array_unique(array_column($review, 0)) as $sql) {
    echo '  ', $sql, "\n";
}

// Every ledger read of the request; one without a condition reads the whole ledger, which no read of the board does since #5267, the project filter reading the review starts by kind and the shared read only the placing rows and the banners' lines (#5268).
$ledgerReads = array_filter($queries, static fn (array $query): bool => str_contains($query[0], 'FROM ledger_event'));
$wholeReads = array_filter($ledgerReads, static fn (array $query): bool => !str_contains($query[0], ' WHERE '));
printf("queries on ledger_event %d (%.1f ms), reading the whole ledger %d\n", count($ledgerReads), array_sum(array_column($ledgerReads, 1)), count($wholeReads));

// Through the board controller's own collaborators, read by reflection, because they are private services a script cannot fetch, and the whole request hides the review read among the page's other reads.
$controller = $container->get(ShowBoardController::class);
$boardRead = new ReflectionProperty($controller, 'boardRead')->getValue($controller);
assert($boardRead instanceof BoardLedgerRead);
printf("shared read: %d rows, %.1f ms\n", count([...$boardRead->now()->events]), median($boardRead->now(...)));
$ledger = new ReflectionProperty($boardRead, 'ledger')->getValue($boardRead);
$buildTasks = new ReflectionProperty($boardRead, 'buildTasks')->getValue($boardRead);
$pages = new ReflectionProperty($controller, 'reviewPages')->getValue($controller);
assert($ledger instanceof Ledger && $buildTasks instanceof CurrentBuildTasks && $pages instanceof LedgerReviewPages);
$events = $ledger->readInOrder();
printf("ledger read %.0f ms\n", median(static fn (): mixed => $ledger->readInOrder()));
// The card read first, so a warmer process cannot favor it.
printf("placed cards %.0f ms\n", median(static fn (): mixed => $pages->cardReadOf($events)->board()));
// Every card priced and marked, the card read part 1 measured, so this part compares against its baseline.
$everyCardPriced = static function () use ($pages, $events): mixed {
    $read = $pages->cardReadOf($events);

    return $read->shownWith(array_merge([], ...array_map($read->board()->cardsIn(...), BoardColumn::cases())));
};
printf("card reviews %.0f ms\n", median($everyCardPriced));
printf("full reviews %.0f ms\n", median(static fn (): mixed => $pages->reviewsWithoutStatusOf($events)));
// The card read alone since #4859, as the live push runs it, timed apart from the banners' reads (the board page places its cards from the banners' whole-ledger read instead): the placing rows read by kind, then the reviewers and calls of the cards the first pages show and of the reviews in progress.
$boundedCards = static function () use ($pages): Board {
    $read = $pages->cardRead();

    return $read->shownWith(array_merge([], ...array_map(static fn (BoardColumn $column): array => $read->board()->pageOf($column)->cards, $read->board()->shownColumns())));
};
printf("bounded card read %.0f ms\n", median($boundedCards));
printf("  of it placing the cards %.0f ms\n", median(static fn (): mixed => $pages->cardRead()->board()));
$shown = shownRoundsOf($ledger, $boundedCards());
printf("rows: whole ledger %d, placing rows %d\n", count([...$events]), count([...$ledger->readOfKinds(LedgerEventKind::BuildStepEnded, ...BoardCardRows::PLACING)]));
// The card read loads reviewer and usage rows in one query; timed here by kind. Reviewer rows go by the shown rounds as subject (plus any stored before they carried one); usage rows carry no subject, so every usage row from the oldest shown or working start on is loaded.
$shownRounds = new Subjects(...$shown['rounds']);
printf("  reviewer rows of %d shown rounds by subject: %d rows, %.1f ms\n", count($shown['rounds']), count([...$ledger->readOfKindsFrom($shown['first'], $shownRounds, ...RoundPayloads::REVIEWER_ROWS)]), median(static fn (): mixed => [...$ledger->readOfKindsFrom($shown['first'], $shownRounds, ...RoundPayloads::REVIEWER_ROWS)]));
printf("  usage rows from the oldest shown start: %d rows, %.1f ms\n", count([...$ledger->readOfKindsFrom($shown['first'], new Subjects(), LedgerEventKind::UsageRecorded)]), median(static fn (): mixed => [...$ledger->readOfKindsFrom($shown['first'], new Subjects(), LedgerEventKind::UsageRecorded)]));
$board = $everyCardPriced();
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

// Opt-in and after the measurement: settled watcher history of many pull requests and three that show a banner now, then the failure and fetch-wait banner reads over the whole ledger, as before #5020, and over the lines HeadBannerLines keeps, as the board reads them now. Rolled back, so the other measurements keep their baseline.
if (in_array('--measure-head-banners', (array) ($_SERVER['argv'] ?? []), true)) {
    $connection->beginTransaction();

    try {
        $seed->headHistory();
        measureHeadBanners($controller, $ledger->readInOrder());
        $response = boardResponse($kernel, 'http://localhost:'.$port.'/?board');
        $banners = new Crawler((string) $response->getContent())->filter('.banner p')->each(static fn (Crawler $banner): string => $banner->text());
        printf("board status %d, banners:\n  %s\n", $response->getStatusCode(), implode("\n  ", $banners));
    } finally {
        $connection->rollBack();
    }
}

// Opt-in and after the measurement: the same active and ended build tasks over a light and a heavy history of older finished runs, then the board render and its build read alone, as a baseline part 2 of #4834 repeats. Each workload is rolled back and the default fixture compared with its state before, because the review-card measurements keep their comparison with a fixture that seeds no build steps.
if (in_array('--measure-build-steps', (array) ($_SERVER['argv'] ?? []), true)) {
    $before = defaultFixture($seed, $pages, $ledger);
    printf("default fixture: %s\n", $before);

    foreach (OLD_BUILD_RUNS as $oldRuns) {
        $connection->beginTransaction();

        try {
            $seed->buildHistory($oldRuns);
            // Cleared, because SQLite gives these rows the positions of the workload rolled back before, and the entity manager would hand those back instead.
            $container->get('doctrine')->getManager()->clear();
            printf("build history: %d older runs per task, events %d, build steps %d, stored rounds %d\n", $oldRuns, $seed->number('SELECT COUNT(*) FROM ledger_event'), $seed->number("SELECT COUNT(*) FROM ledger_event WHERE kind = 'build_step_ended'"), $seed->number('SELECT COUNT(*) FROM review_round'));
            printf("  cold catch-up of the kept build state: %s\n", coldCatchUp($buildTasks));
            printf("  board render: %s\n", boardRender($kernel, 'http://localhost:'.$port.'/?board'));
            printf("  build read: %s\n", buildRead($buildTasks, $boardRead));
            printf("  replayed build read, as before #5085: %s\n", replayedBuildRead($pages, $ledger->readOfKind(LedgerEventKind::BuildStepEnded)));
        } finally {
            $connection->rollBack();
        }

        $after = defaultFixture($seed, $pages, $ledger);

        if ($after !== $before) {
            throw new RuntimeException(sprintf('The rollback changed the default fixture: %s', $after));
        }

        printf("  rolled back, default fixture unchanged: %s\n", $after);
    }
}

// Opt-in and after the measurement: the same light and heavy build workloads, stored straight into the ledger as rows from before the kept state, so the state's first read applies them; then every task and its active flag compared with the board's build input. Each workload is rolled back with the state it wrote, and the default fixture and the empty state compared with before, so the review-card measurements keep their baseline.
if (in_array('--verify-build-state', (array) ($_SERVER['argv'] ?? []), true)) {
    $before = defaultFixture($seed, $pages, $ledger).', '.keptBuildState($seed);
    printf("default fixture: %s\n", $before);

    foreach (OLD_BUILD_RUNS as $oldRuns) {
        $connection->beginTransaction();

        try {
            $seed->buildHistory($oldRuns);
            // Cleared, because SQLite gives these rows the positions of the workload rolled back before, and the entity manager would hand those back instead.
            $container->get('doctrine')->getManager()->clear();
            printf("build history: %d older runs per task, build steps %d\n", $oldRuns, $seed->number("SELECT COUNT(*) FROM ledger_event WHERE kind = 'build_step_ended'"));
            $current = new CurrentBuildTasks($connection, new DoctrineLedgerProjections($connection), new CurrentBuildState($connection), $ledger);
            printf("  backfilled: %s\n", buildState($pages, $ledger->readInOrder(), $current));
            // An ended task starts again through the ledger's own append, so the state the append's flush writes is compared too.
            $restarted = ['project' => 'widgets', 'task' => (string) (5000 + 2 * BUILD_TASKS), 'run' => Uuid::v7()->toRfc4122(), 'step' => BuildStep::Task->value, 'outcome' => BuildStepOutcome::Passed->value, 'failure' => null];
            $appended = $ledger->append(new LedgerEvent(LedgerEventKind::BuildStepEnded, json_encode($restarted, JSON_THROW_ON_ERROR)));

            if (!$appended->succeeded()) {
                throw new RuntimeException(sprintf('The append failed: %s', $appended->failure));
            }

            printf("  appended, stored by the append's own flush: %s\n", storedByTheAppend($seed, $restarted['task']));
            printf("  appended: %s\n", buildState($pages, $ledger->readInOrder(), $current));
            printf("  %s\n", keptBuildState($seed));
        } finally {
            $connection->rollBack();
        }

        $after = defaultFixture($seed, $pages, $ledger).', '.keptBuildState($seed);

        if ($after !== $before) {
            throw new RuntimeException(sprintf('The rollback changed the default fixture: %s', $after));
        }

        printf("  rolled back, default fixture unchanged: %s\n", $after);
    }
}

// The cards the column pages show and the reviews in progress, with a digest of the shown cards' titles, so two runs can be compared at the same displayed load.
function displayedLoad(Response $response): string
{
    $page = new Crawler((string) $response->getContent());
    $cards = $page->filter('.col-cards > article:not([data-off-page])')->each(static fn (Crawler $card): string => $card->attr('data-project').' '.$card->filter('.title')->text());
    $working = $page->filter('#working-now .w-count');

    return sprintf('%d cards on the column pages (digest %s), %s working now', count($cards), hash('xxh128', implode("\n", $cards)), 0 === $working->count() ? '0' : $working->text());
}

// Refused unless the board answers, so no mode prints the figures of an error page.
function boardResponse(Kernel $kernel, string $address): Response
{
    $request = Request::create($address);
    $request->setSession(new Session(new MockArraySessionStorage()));
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);

    if (!$response->isSuccessful()) {
        throw new RuntimeException(sprintf('The board at %s answered %d.', $address, $response->getStatusCode()));
    }

    return $response;
}

// The first read timed apart, because it applies every stored step, while the later reads find the state caught up and read it alone.
function buildState(LedgerReviewPages $pages, RecordedEvents $events, CurrentBuildTasks $current): string
{
    $started = hrtime(true);
    $kept = $current->all();
    $firstRead = (hrtime(true) - $started) / 1e6;
    $read = new ReflectionMethod($pages, 'tasks')->invoke($pages, $events);
    assert(is_array($read));
    $board = array_map(describedTask(...), $read);
    $state = array_map(describedTask(...), $kept);

    if ($state !== $board) {
        throw new RuntimeException(sprintf("The kept build state differs from the board's build input:\n  kept:  %s\n  board: %s", implode(', ', $state), implode(', ', $board)));
    }

    $active = count(array_filter($kept, static fn (BuildTask $task): bool => $task->inFlight));

    return sprintf('kept state agrees with the board build input on %d tasks in order (%d active, %d ended), first read %.1f ms, caught-up read median %.1f ms', count($kept), $active, count($kept) - $active, $firstRead, median($current->all(...)));
}

// Mixed, because the board's read is reached by reflection, so a value that is no task shows its type and fails the comparison.
function describedTask(mixed $task): string
{
    return $task instanceof BuildTask ? sprintf('%s/%s %s', $task->project, $task->task, $task->inFlight ? 'active' : 'ended') : get_debug_type($task);
}

// Read before any catch-up, because a read through CurrentBuildTasks::all() would apply a row the append's flush missed: the position and count must already include the new row, so the comparison after it reads only what the append stored.
function storedByTheAppend(LedgerSeed $seed, string $task): string
{
    $newest = $seed->number("SELECT MAX(position) FROM ledger_event WHERE kind = 'build_step_ended'");
    $rows = $seed->number("SELECT COUNT(*) FROM ledger_event WHERE kind = 'build_step_ended'");
    $applied = $seed->number('SELECT position FROM ledger_projection WHERE name = ?', [CurrentBuildState::class]);
    $appliedRows = $seed->number('SELECT applied_rows FROM ledger_projection WHERE name = ?', [CurrentBuildState::class]);
    $shown = $seed->number(sprintf("SELECT shown_last FROM dashboard_build_task WHERE project = 'widgets' AND task = '%s' AND in_flight = TRUE", $task));

    if ($applied !== $newest || $appliedRows !== $rows || $shown !== $newest) {
        throw new RuntimeException(sprintf('The append did not update the kept state: applied %d of %d (%d of %d rows), task shown at %d', $applied, $newest, $appliedRows, $rows, $shown));
    }

    return sprintf('applied up to position %d (%d rows), task %s active at %d', $applied, $appliedRows, $task, $shown);
}

function keptBuildState(LedgerSeed $seed): string
{
    return sprintf('kept build tasks %d, projection positions %d', $seed->number('SELECT COUNT(*) FROM dashboard_build_task'), $seed->number('SELECT COUNT(*) FROM ledger_projection'));
}

// The counts and the Done page's cards, because those are what the review-card measurements compare.
function defaultFixture(LedgerSeed $seed, LedgerReviewPages $pages, Ledger $ledger): string
{
    $board = $pages->cardReadOf($ledger->readInOrder())->board();
    $counts = array_map(static fn (BoardColumn $column): string => $column->name.' '.$board->countOf($column), BoardColumn::cases());
    $done = array_map(static fn (Review $card): string => $card->latest()->round, $board->pageOf(BoardColumn::Done)->cards);

    return sprintf('events %d, build steps %d, stored rounds %d, cards %s, Done page %d cards %s', $seed->number('SELECT COUNT(*) FROM ledger_event'), $seed->number("SELECT COUNT(*) FROM ledger_event WHERE kind = 'build_step_ended'"), $seed->number('SELECT COUNT(*) FROM review_round'), implode(', ', $counts), count($done), hash('xxh128', implode(',', $done)));
}

// The first request warms the container for the new rows, so it is left out of the times.
function boardRender(Kernel $kernel, string $address): string
{
    $times = [];
    $statuses = [];

    for ($run = 0; $run <= RUNS; ++$run) {
        $request = Request::create($address);
        $request->setSession(new Session(new MockArraySessionStorage()));
        $started = hrtime(true);
        $response = $kernel->handle($request);
        $elapsed = (hrtime(true) - $started) / 1e6;
        $kernel->terminate($request, $response);

        if (!$response->isSuccessful()) {
            throw new RuntimeException(sprintf('The board at %s answered %d.', $address, $response->getStatusCode()));
        }

        if (0 < $run) {
            $times[] = $elapsed;
            $statuses[] = $response->getStatusCode();
        }
    }

    sort($times);

    return sprintf('status %s, median %.0f ms over %d runs', implode(' ', array_unique($statuses)), $times[intdiv(count($times), 2)], count($times));
}

// Timed apart from the board, because the seeded steps are stored straight into the ledger, as rows from before the kept state, so only the first read applies them; a later read finds the state caught up.
function coldCatchUp(CurrentBuildTasks $buildTasks): string
{
    $started = hrtime(true);
    $buildTasks->catchUp();

    return sprintf('%.1f ms', (hrtime(true) - $started) / 1e6);
}

// The board page's own build read since #5085: the kept state read in the board's snapshot, timed alone and with the snapshot's shared read of the cards' and banners' rows, which holds no build step.
function buildRead(CurrentBuildTasks $buildTasks, BoardLedgerRead $boardRead): string
{
    $moment = $boardRead->now();
    $steps = count(array_filter([...$moment->events], static fn (RecordedEvent $recorded): bool => LedgerEventKind::BuildStepEnded === $recorded->event->kind));

    return sprintf('kept state: %s, median %.1f ms; board snapshot with %d rows, %d of them build steps, median %.1f ms', countedTasks($moment->tasks), median($buildTasks->current(...)), count([...$moment->events]), $steps, median($boardRead->now(...)));
}

// Through the private tasks() by reflection, because it is the replay the board read before #5085 (LedgerBuildSteps::in()), given only the build steps so it is timed apart from every other read.
function replayedBuildRead(LedgerReviewPages $pages, RecordedEvents $steps): string
{
    $tasks = new ReflectionMethod($pages, 'tasks');
    $read = $tasks->invoke($pages, $steps);
    assert(is_array($read));

    return sprintf('%s, median %.1f ms', countedTasks($read), median(static fn (): mixed => $tasks->invoke($pages, $steps)));
}

/**
 * @param array<mixed> $tasks
 */
function countedTasks(array $tasks): string
{
    $active = count(array_filter($tasks, static fn (mixed $task): bool => $task instanceof BuildTask && $task->inFlight));
    $ended = count($tasks) - $active;

    if (BUILD_TASKS !== $active || BUILD_TASKS !== $ended) {
        throw new RuntimeException(sprintf('Expected %d active and %d ended build tasks, read %d and %d.', BUILD_TASKS, BUILD_TASKS, $active, $ended));
    }

    return sprintf('%d active and %d ended tasks', $active, $ended);
}

// Opt-in and after the measurement: settled boot history of main and two projects whose main fails now, then the boot banner read over the whole ledger. Rolled back in its own transaction, so the head banner seed and the other measurements keep their baseline.
if (in_array('--measure-main-banners', (array) ($_SERVER['argv'] ?? []), true)) {
    $connection->beginTransaction();

    try {
        $seed->mainHistory();
        // Cleared, because SQLite gives these rows the positions of the head banner rows rolled back above, and the entity manager would hand those back instead.
        $container->get('doctrine')->getManager()->clear();
        measureMainBanners($controller, $ledger->readInOrder());
        $response = boardResponse($kernel, 'http://localhost:'.$port.'/?board');
        $banners = new Crawler((string) $response->getContent())->filter('.banner p')->each(static fn (Crawler $banner): string => $banner->text());
        printf("board status %d, banners:\n  %s\n", $response->getStatusCode(), implode("\n  ", $banners));
    } finally {
        $connection->rollBack();
    }
}

// The completed cards' rounds and the oldest start among them, repeating BoardCardRows' reads apart so each is timed and counted on its own, because the ledger contract reports no row count.
/**
 * @return array{rounds: list<string>, first: Uuid}
 */
function shownRoundsOf(Ledger $ledger, Board $board): array
{
    $cards = array_filter(array_merge([], ...array_map($board->cardsIn(...), BoardColumn::cases())), static fn (Review $card): bool => [] !== $card->latest()->outcomes);
    $rounds = array_values(array_unique(array_merge([], ...array_map(static fn (Review $card): array => array_map(static fn (ReviewedRound $round): string => $round->round, $card->rounds), $cards))));
    $wanted = array_flip($rounds);
    $first = array_find([...$ledger->readOfKind(LedgerEventKind::ReviewStarted)], static function (RecordedEvent $recorded) use ($wanted): bool {
        $payload = json_decode($recorded->event->payload, true);

        return is_array($payload) && is_string($payload['round'] ?? null) && isset($wanted[$payload['round']]);
    });

    if (!$first instanceof RecordedEvent) {
        throw new RuntimeException('No shown card has a readable start.');
    }

    return ['rounds' => $rounds, 'first' => $first->id];
}

function measureMainBanners(ShowBoardController $controller, RecordedEvents $events): void
{
    $mains = new ReflectionProperty($controller, 'failingMains')->getValue($controller);
    assert($mains instanceof FailingMains);
    $boots = count(array_filter([...$events], static fn (RecordedEvent $recorded): bool => in_array($recorded->event->kind, [LedgerEventKind::MainBootFailed, LedgerEventKind::BootResultComputed], true)));
    printf("events %d, main boot lines %d; failing mains over the whole ledger %.1f ms, %d banners\n", count([...$events]), $boots, median(static fn (): mixed => $mains->in($events)), count($mains->in($events)));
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
    $response = boardResponse($kernel, $address);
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

    /**
     * @param list<string> $parameters
     */
    public function number(string $sql, array $parameters = []): int
    {
        $number = $this->connection->fetchOne($sql, $parameters);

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

    // Calls and account picks, because no card or banner shows them, so the board's displayed load stays the same while the history doubles (#5268); dated before the default history, as an install that grew holds them.
    public function olderCalls(): void
    {
        $this->at = new DateTimeImmutable('2026-11-28 08:00:00', new DateTimeZone('UTC'));
        $this->connection->beginTransaction();

        for ($row = 0; $row < DEFAULT_ROWS; $row += 3) {
            $this->at = $this->at->modify('+1 second');
            $call = Uuid::v7()->toRfc4122();
            $this->append('account_picked', ['account' => 'account-a', 'call' => $call]);
            $this->append('usage_recorded', ['call' => $call, 'phase' => 'started', 'project' => 'widgets', 'tier' => 'standard', 'model' => 'model-a']);
            $this->append('usage_recorded', ['call' => $call, 'phase' => 'settled', 'usages' => [['model' => 'model-a', 'prompt' => 4000, 'completion' => 600, 'total' => 4600]]]);
        }

        $this->connection->commit();
        $this->at = new DateTimeImmutable('2026-12-01 08:00:00', new DateTimeZone('UTC'));
    }

    // As many judged reviews of other pull requests as the default history, three days before it and before the quieter project, so they fill only later Done pages.
    public function olderReviews(): void
    {
        $this->at = new DateTimeImmutable('2026-11-28 08:00:00', new DateTimeZone('UTC'));
        $this->connection->beginTransaction();

        for ($change = OLDER_CHANGES_FROM; $change < OLDER_CHANGES_FROM + CHANGES; ++$change) {
            for ($number = 1; $number <= ROUNDS_PER_CHANGE; ++$number) {
                $this->round($change, $number);
            }
        }

        $this->connection->commit();
        $this->at = new DateTimeImmutable('2026-12-01 08:00:00', new DateTimeZone('UTC'));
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

    // A day after the busy project's rounds, with every older run written before the current ones, because a task's latest run decides its state.
    public function buildHistory(int $oldRuns): void
    {
        $this->at = new DateTimeImmutable('2026-12-02 08:00:00', new DateTimeZone('UTC'));

        for ($old = 1; $old <= $oldRuns; ++$old) {
            for ($task = 1; $task <= 2 * BUILD_TASKS; ++$task) {
                $this->buildRun($task, BuildStep::cases());
            }
        }

        for ($task = 1; $task <= 2 * BUILD_TASKS; ++$task) {
            $this->currentRun($task);
        }
    }

    // Settled cycles that show no banner, each with a computed failure and a crash that raise nothing, then widgets failing with a late computed success of an old pair inside its run and gadgets failing as the store reads it, so the late success must not clear widgets.
    public function mainHistory(): void
    {
        for ($cycle = 1; $cycle <= BOOT_CYCLES; ++$cycle) {
            $about = ['project' => 'widgets', 'tool_fingerprint' => 'tools-1'];
            $this->watcherLine('main_boot_failed', $about + ['main' => 'old-'.$cycle, 'reason' => 'Old failure.'], null);
            $this->watcherLine('boot_result_computed', $about + ['main' => 'old-'.$cycle.'-computed', 'state' => 'failed', 'reason' => 'Computed failure.'], null);
            $this->watcherLine('boot_result_computed', $about + ['main' => 'old-'.$cycle.'-crash', 'state' => 'crashed', 'reason' => ''], null);
            $this->watcherLine('boot_result_computed', $about + ['main' => 'old-'.$cycle.'-booted', 'state' => 'booted', 'reason' => ''], null);
            $this->watcherLine('boot_result_computed', $about + ['main' => 'old-'.$cycle.'-booted', 'state' => 'booted', 'reason' => '', 'read_from' => 'store'], null);
        }

        $this->watcherLine('main_boot_failed', ['project' => 'widgets', 'main' => 'now-1', 'tool_fingerprint' => 'tools-1', 'reason' => 'The health check timed out.'], null);
        $this->watcherLine('boot_result_computed', ['project' => 'gadgets', 'main' => 'now-1', 'tool_fingerprint' => 'tools-1', 'state' => 'failed', 'reason' => 'Port 8080 is taken.', 'read_from' => 'store'], null);
        $this->watcherLine('boot_result_computed', ['project' => 'widgets', 'main' => 'old-1-booted', 'tool_fingerprint' => 'tools-1', 'state' => 'booted', 'reason' => ''], null);
        $this->watcherLine('main_boot_failed', ['project' => 'widgets', 'main' => 'now-2', 'tool_fingerprint' => 'tools-1', 'reason' => 'The health check still times out.'], null);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function watcherLine(string $kind, array $payload, ?string $subject): void
    {
        $this->at = $this->at->modify('+1 minute');
        $this->append($kind, $payload, $subject);
    }

    /**
     * @param list<BuildStep> $passed
     */
    // The rows the build writes for a run, because LedgerBuildSteps leaves out any other shape; a passed push names the pull request step after it, as a run with that step does.
    private function buildRun(int $task, array $passed, ?BuildStep $failed = null): void
    {
        $run = Uuid::v7()->toRfc4122();
        $row = static fn (BuildStep $step, BuildStepOutcome $outcome, ?string $failure): array => ['project' => 'widgets', 'task' => (string) (5000 + $task), 'run' => $run, 'step' => $step->value, 'outcome' => $outcome->value, 'failure' => $failure, 'stop_cause' => null, 'usage' => null];

        foreach ($passed as $step) {
            $this->at = $this->at->modify('+1 second');
            $this->append('build_step_ended', $row($step, BuildStepOutcome::Passed, null) + (BuildStep::Push === $step ? ['next' => BuildStep::PullRequest->value] : []));
        }

        if ($failed instanceof BuildStep) {
            $this->at = $this->at->modify('+1 second');
            $this->append('build_step_ended', $row($failed, BuildStepOutcome::Failed, 'The build job stopped.'));
        }
    }

    // Still building after the clone, a failed build job or a finished pull request step, because those are the three states the build read tells apart.
    private function currentRun(int $task): void
    {
        $started = array_slice(BuildStep::cases(), 0, 3);

        if ($task <= BUILD_TASKS) {
            $this->buildRun($task, $started);

            return;
        }

        if (0 === $task % 2) {
            $this->buildRun($task, BuildStep::cases());

            return;
        }

        $this->buildRun($task, $started, BuildStep::BuildJob);
    }

    // The last round of every tenth change of the default history stays unjudged, so In review holds cards too; the older history is all judged.
    private function round(int $change, int $number): void
    {
        $this->at = $this->at->modify('+1 minute');
        $judged = $change >= OLDER_CHANGES_FROM || 0 !== $change % 10 || ROUNDS_PER_CHANGE !== $number;
        $round = Uuid::v7();
        $id = $round->toRfc4122();
        $address = 'https://github.com/acme/widgets/pull/'.$change;
        $this->store($round, ['state' => $judged ? RoundState::Judged->value : RoundState::Collecting->value, 'change_ref' => $address, 'round_number' => $number]);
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
            $this->append('verdict_received', $row + ['decision' => 'changes', 'findings' => 2, 'mode' => 'live'], $id);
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
