<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Closure;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Dashboard\Infrastructure\CurrentBuildTasks;
use Intakt\Core\Dashboard\Infrastructure\ReplayMarks;
use Intakt\Core\Dashboard\Infrastructure\RoundLock;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Core\Merge\Infrastructure\StoredLandingBoards;
use Intakt\Core\Review\Contract\LatestRoundStatus;
use Intakt\Core\Review\Contract\ReplayMark;
use Intakt\Core\Review\Contract\ReviewStatus;
use Intakt\Core\Review\Infrastructure\StoredLatestRoundStatus;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerPanels;
use Intakt\Core\Server\Contract\ServerReading;
use Intakt\Core\Server\Contract\ServerStatus;
use Intakt\Core\Watcher\Contract\GreenHeads;
use Intakt\Core\Watcher\Infrastructure\StoredGreenHeads;
use Intakt\Tests\Core\Merge\LedgerLandingOrder;
use Intakt\Tests\Core\Server\RecordedAdminApi;
use Intakt\Tests\Support\BehindLedgerProjections;
use Intakt\Tests\Support\NoStoredReviewers;
use Intakt\Tests\Support\PinnableClock;
use Intakt\Tests\Support\ReplayMarkBus;
use Intakt\Tests\Support\WebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

abstract class DashboardPageTestCase extends WebTestCase
{
    protected DashboardLedger $ledger;

    protected KernelBrowser $browser;

    protected ServerStatus $server;

    protected LandingSlots $landing;

    // None by default, as for a review never published, so each card is placed by its judge's call.
    protected ?ReviewStatus $publishedStatus = null;

    // Answers in place of publishedStatus when set, so a test can tell a status read inside the board's snapshot from one read after it.
    /** @var (Closure(): ?ReviewStatus)|null */
    protected ?Closure $publishedStatusRead = null;

    private ReplayMarkBus $replayMarks;

    protected function setUp(): void
    {
        $this->browser = self::createClient(server: ['HTTP_HOST' => 'localhost:7780']);
        $this->serveFromMemory();
    }

    // Apart from the client, so a test can create the clock first and prove this setup still sets the moment.
    protected function serveFromMemory(): void
    {
        $this->ledger = new DashboardLedger();
        // The ledger stamps its rows at one moment, so a round only counts as overdue in the tests that move the clock on.
        self::clockAt('2026-10-28T12:00:00+00:00');
        // Answered without the database, because these pages read every other fact from the ledger in memory and a page test creates no schema.
        $this->replayMarks = new ReplayMarkBus();
        $this->serveTheSameFactsIn(self::getContainer());
    }

    // A kernel of its own, as another worker of the install would be, that reads the same ledger and replay marks at the same moment.
    protected function anotherWorker(): KernelInterface
    {
        $kernel = self::createKernel();
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $clock = $container->get(ClockInterface::class);
        assert($clock instanceof PinnableClock);
        $clock->pinAt('2026-10-28T12:00:00+00:00');
        $this->serveTheSameFactsIn($container);

        return $kernel;
    }

    // Taken through the application's factory on the same file store, so it stands for a press of another worker that still runs.
    protected function holdReviewLock(string $firstRound): LockInterface
    {
        $lock = self::getContainer()->get(LockFactory::class)->createLock(RoundLock::KEY_PREFIX.$firstRound);
        self::assertTrue($lock->acquire());

        return $lock;
    }

    /**
     * @return Closure(): ?bool
     */
    // Asked by the first listener of the main response, so it tells whether a press arriving while the answer is still built would find the review free.
    protected function reviewFreeWhileAnswering(string $firstRound): Closure
    {
        $free = null;
        $locks = self::getContainer()->get(LockFactory::class);
        self::getContainer()->get('event_dispatcher')->addListener(KernelEvents::RESPONSE, static function (ResponseEvent $event) use ($locks, $firstRound, &$free): void {
            if (!$event->isMainRequest()) {
                return;
            }

            $lock = $locks->createLock(RoundLock::KEY_PREFIX.$firstRound);
            $free = $lock->acquire();
            $lock->release();
        }, PHP_INT_MAX);

        return static function () use (&$free): ?bool {
            return $free;
        };
    }

    /**
     * @return list<string>
     */
    protected static function reviewLockFiles(): array
    {
        $files = glob(self::getContainer()->getParameter('kernel.cache_dir').'/locks/sf.'.RoundLock::KEY_PREFIX.'*');

        return false === $files ? [] : $files;
    }

    protected function flagAsReplay(string $project): void
    {
        $this->replayMarks->flag($project);
    }

    protected function storeRoundAs(string $round, ReplayMark $mark): void
    {
        $this->replayMarks->store($round, $mark);
    }

    /**
     * @return list<string>
     */
    protected function roundsAskedForTheirReplayMark(): array
    {
        return $this->replayMarks->roundsAsked();
    }

    private function serveTheSameFactsIn(TestContainer $container): void
    {
        $container->set(Ledger::class, $this->ledger);
        // The kept build state is behind that ledger, so the board and the project filter read the build steps from it, as they do when a step commits after their catch-up.
        $container->set(CurrentBuildTasks::class, BehindLedgerProjections::buildTasksOver($this->ledger));
        $container->set(ReplayMarks::class, new ReplayMarks($this->replayMarks));
        // The published status in memory too, for the same reason; read through a stub, because the container refuses a second replacement.
        $statuses = self::createStub(LatestRoundStatus::class);
        $statuses->method('forBoard')->willReturnSelf();
        $statuses->method('ofRound')->willReturnCallback(fn (): ?ReviewStatus => $this->publishedStatusRead instanceof Closure ? ($this->publishedStatusRead)() : $this->publishedStatus);
        $container->set(StoredLatestRoundStatus::class, $statuses);
        // No stored reviewer, because every page with an unjudged round reads the ended ones from a table and a page test creates no schema.
        $container->set(ReviewerPanels::class, NoStoredReviewers::panels($container->get(EntityManagerInterface::class)));
        // No green head, because the project cards read them from a table and a page test creates no schema.
        $container->set(StoredGreenHeads::class, self::createStub(GreenHeads::class));
        // Recorded answers, because the board reads the server status on every load and no test may reach a live admin API; read through a stub, because the container refuses a second replacement.
        $this->server = new RecordedAdminApi()->status();
        $status = self::createStub(ServerStatus::class);
        $status->method('read')->willReturnCallback(fn (): ServerReading => $this->server->read());
        $container->set(ServerStatus::class, $status);
        // Empty slots in a database of their own, because the project pages read the slot marks beside the count and a page test creates no schema.
        $slots = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $slots->executeStatement('CREATE TABLE build_slot (number INTEGER PRIMARY KEY, task BLOB, project TEXT, branch TEXT, on_expiring_room BOOLEAN NOT NULL DEFAULT 0)');
        $container->set(BuildSlots::class, new BuildSlots($slots));
        // The landing tables beside them, because the project pages read the landing holder and queue from them.
        $slots->executeStatement('CREATE TABLE landing_slot (project TEXT PRIMARY KEY, change_id TEXT, head TEXT, taken_at TEXT, job_started_at TEXT, turn INTEGER NOT NULL DEFAULT 0, merged TEXT, merged_turn INTEGER, merge_shown_at TEXT, content_before_push TEXT, merged_main TEXT)');
        $slots->executeStatement('CREATE TABLE landing_head (project TEXT, change_id TEXT, head TEXT, ready_at TEXT, sent_by_round TEXT, sent_by_round_ready_at TEXT, PRIMARY KEY (project, change_id))');
        $this->landing = new LandingSlots($slots);
        $container->set(StoredLandingBoards::class, new StoredLandingBoards($this->landing, LedgerLandingOrder::over($this->ledger)));
    }
}
