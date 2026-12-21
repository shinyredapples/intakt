<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Dashboard\Contract\DashboardTopics;
use Intakt\Core\Dashboard\Contract\LiveEvent;
use Intakt\Core\Dashboard\Contract\LiveUpdates;
use Intakt\Core\Dashboard\Infrastructure\ProjectCards;
use Intakt\Core\Dashboard\Infrastructure\ProjectCardsWatcherUpdates;
use Intakt\Core\Job\Contract\JobImages;
use Intakt\Core\Job\Contract\JobRunner;
use Intakt\Core\Lanes\Contract\PushedHeadSizing;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\Panel;
use Intakt\Core\Review\Contract\PanelReviewer;
use Intakt\Core\Review\Contract\Panels;
use Intakt\Core\Review\Contract\QuorumPolicy;
use Intakt\Core\Review\Contract\ReviewerModel;
use Intakt\Core\Review\Contract\ReviewerRole;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\ChangesHandedToIntakt;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchedProjects;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchPullRequests;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchPullRequestsHandler;
use Intakt\Plugin\Forge\Contract\ChangeAuthorship;
use Intakt\Plugin\Forge\Contract\StatusLabels;
use Intakt\Tests\Core\Dashboard\Infrastructure\PublishedLiveEvents;
use Intakt\Tests\Core\Git\TemporaryRepository;
use Intakt\Tests\Core\Lanes\WithinTheSizeLimit;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Core\Watcher\RecordedPullRequests;
use Intakt\Tests\Plugin\LocalGitForge\RecordingBootJobs;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\LargeLedgerHistory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Process\Process;

// On SQLite with the ledger of an install that ran for months, because its scheduled watcher pass died out of memory every two minutes once the ledger outgrew the limit (#5270). On another database the test skips, as the reviewer start's test does.
#[Group('persistence')]
#[CoversClass(ChangesHandedToIntakt::class)]
#[CoversClass(ProjectCards::class)]
#[CoversClass(ProjectCardsWatcherUpdates::class)]
#[CoversClass(WatchPullRequestsHandler::class)]
final class WatcherPassOnALargeLedgerTest extends KernelTestCase
{
    private const string PROJECT = 'widgets';
    private const string RECORDING_VARIABLE = 'WATCHER_RECORDING';
    private const int MEMORY_LIMIT = 128 * 1024 * 1024;

    private TemporaryRepository $repository;

    private string $recording;

    private RoundFixture $fixture;

    private PublishedLiveEvents $hub;

    // A process of its own, so the memory earlier tests of the suite still hold does not count against the limit.
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAReviewerStartsAndAWatcherPassCompletesWithFiftyThousandLedgerEventsWithinTheMemoryLimit(): void
    {
        if (!$this->entities()->getConnection()->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('The out-of-memory passes were seen on SQLite, and the history is written straight to its table on a connection of its own.');
        }

        $history = new LargeLedgerHistory($this->entities()->getConnection(), self::PROJECT);
        $history->record($this->fixture->clock->now());
        $this->entities()->clear();

        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $this->fixture->start(1);
        $this->fixture->deliver($this->fixture->bus->messages[0], new VerdictPerRole());
        $this->watcherPass();
        $peak = memory_get_peak_usage();

        self::assertGreaterThanOrEqual(LargeLedgerHistory::EVENTS, $history->events());
        self::assertCount(1, $this->fixture->updates->started);
        self::assertCount(1, $this->payloadsOf(LedgerEventKind::RoundQueued));
        self::assertLessThan(self::MEMORY_LIMIT, $peak, sprintf('The reviewer start and the watcher pass peaked at %d bytes, %d above the %d in use before.', $peak, $peak - $before, $before));
        self::assertSame([number_format(LargeLedgerHistory::TOKENS), number_format(LargeLedgerHistory::REVIEWS)], $this->publishedFigures(), sprintf('Peaked at %d bytes.', $peak));
    }

    protected function setUp(): void
    {
        $this->repository = new TemporaryRepository();
        $this->repository->commitFile('composer.json', '{"name": "intakt-test/widgets"}');
        $this->repository->checkoutNewBranch('feature');
        $head = $this->repository->commitFile('feature.php', "<?php\n");
        $this->repository->checkout('main');
        $this->recording = $this->repository->path.'.recording.json';
        $at = '2026-11-01T00:00:00+00:00';
        new Filesystem()->dumpFile($this->recording, json_encode([
            'pulls' => [['number' => 12, 'title' => 'fix: keep the widgets', 'head' => ['sha' => $head], 'updated_at' => $at, 'author_trusted' => false, 'body' => null]],
            'workflow_runs' => [['name' => 'ci', 'event' => 'pull_request', 'head_sha' => $head, 'created_at' => $at, 'status' => 'completed', 'conclusion' => 'success']],
        ], JSON_THROW_ON_ERROR));
        $_SERVER[self::RECORDING_VARIABLE] = $_ENV[self::RECORDING_VARIABLE] = $this->recording;
        self::warmTheContainer();
        $this->scriptTheForge();
        $this->fixture = new RoundFixture(self::getContainer());
    }

    protected function tearDown(): void
    {
        unset($_SERVER[self::RECORDING_VARIABLE], $_ENV[self::RECORDING_VARIABLE]);
        new Filesystem()->remove($this->recording);
        $this->repository->remove();
        parent::tearDown();
    }

    // In a process of its own and with this one's environment, so the kernel this process boots loads a compiled container as a running worker does: a cold cache (a fresh checkout in CI) would otherwise compile it here, and the compiler's memory, held for the rest of the process, made the measured peak cross the limit with no ledger read to blame.
    private static function warmTheContainer(): void
    {
        new Process([PHP_BINARY, 'bin/console', 'list', '--no-interaction'], dirname(__DIR__, 5))->mustRun();
    }

    // Before anything reads the container, because a service it already made cannot be replaced; the author is untrusted, so the pass boots nothing and only queues the round.
    private function scriptTheForge(): void
    {
        $container = self::getContainer();
        $recorded = $container->get(RecordedPullRequests::class);
        self::assertInstanceOf(RecordedPullRequests::class, $recorded);
        $container->set(WatchedProjects::class, new WatchedProjects([self::PROJECT => ['repository' => $this->repository->path, 'base' => 'main', 'task' => 'Review the change against its title.']], $recorded, $recorded));
        $container->set(JobRunner::class, RecordingBootJobs::booted("{\"status\":\"ready\"}\n"));
        $images = self::createStub(JobImages::class);
        $images->method('idOf')->willReturn(str_repeat('2', 64));
        $container->set(JobImages::class, $images);
        $container->set(ChangeAuthorship::class, self::createStub(ChangeAuthorship::class));
        $container->set(PushedHeadSizing::class, new WithinTheSizeLimit());
        $panels = self::createStub(Panels::class);
        $panels->method('panelForChange')->willReturn(new Panel([new PanelReviewer(new ReviewerRole('core', 'Review the change.'), new ReviewerModel(Tier::Strong, Provider::Anthropic), 10)], QuorumPolicy::All));
        $container->set(Panels::class, $panels);
        $container->set(StatusLabels::class, new RecordedStatusLabels());
        $this->hub = new PublishedLiveEvents();
        $container->set(LiveUpdates::class, $this->hub);
    }

    private function entities(): EntityManagerInterface
    {
        return $this->fixture->entities;
    }

    // The tick and the worker's end of its message, because the cards the watcher's lines moved are published only then.
    private function watcherPass(): void
    {
        $handler = self::getContainer()->get(WatchPullRequestsHandler::class);
        self::assertInstanceOf(WatchPullRequestsHandler::class, $handler);
        $handler(new WatchPullRequests(self::PROJECT));
        $events = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $events);
        $events->dispatch(new WorkerMessageHandledEvent(new Envelope(new WatchPullRequests(self::PROJECT)), 'scheduler_watcher'));
    }

    /**
     * @return list<mixed>
     */
    private function payloadsOf(LedgerEventKind $kind): array
    {
        $ledger = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);

        return array_map(static fn ($recorded): mixed => json_decode($recorded->event->payload, true, flags: JSON_THROW_ON_ERROR), iterator_to_array($ledger->readOfKind($kind), false));
    }

    // The tokens and checked reviews of the project's card as the pass published it, because those are the totals counted within the memory measured.
    /**
     * @return list<string>
     */
    private function publishedFigures(): array
    {
        $card = 'data-project="'.self::PROJECT.'"';
        $last = array_last(array_filter($this->hub->events, static fn (LiveEvent $event): bool => DashboardTopics::SHELL === $event->topic && str_contains($event->turboStream, $card) && str_contains($event->turboStream, '<dt>Tokens</dt>')));
        self::assertNotNull($last, 'The pass published no project cards.');
        $stream = $last->turboStream;

        if (1 !== preg_match('#<dt>Tokens</dt><dd>([0-9,]+)</dd>.*?<dt>Checked</dt><dd>([0-9,]+)</dd>#s', substr($stream, (int) strpos($stream, $card)), $figures)) {
            self::fail('The published card shows no tokens and checked reviews.');
        }

        return [$figures[1], $figures[2]];
    }
}
