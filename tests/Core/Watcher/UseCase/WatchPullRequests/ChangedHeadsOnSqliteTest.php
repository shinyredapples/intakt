<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Lanes\Infrastructure\ClosedChangeHeads;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\ForgetClosedHeads\ForgetClosedHeads;
use Intakt\Core\Lanes\UseCase\QueuePushedHead\QueuePushedHead;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Watcher\Contract\WatcherLineSubject;
use Intakt\Core\Watcher\Domain\PendingHead;
use Intakt\Core\Watcher\Domain\SeenChange;
use Intakt\Core\Watcher\Infrastructure\ReviewSlots;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\FindChangedPullRequests;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\SeenListings;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\ChangedHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\ChangesHandedToIntakt;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\DiscardedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\PendingHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StartedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\ChangeAuthorship;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Merge\NothingLands;
use Intakt\Tests\Core\Watcher\Infrastructure\DeployAdmission;
use Intakt\Tests\Core\Watcher\Infrastructure\StalledRounds;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordedForge;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordingLogger;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\FirstStatementOfATransaction;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\SecondProcess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Throwable;

// Two processes on one database file, as the watcher and a worker of an install, because the lock holder must commit independently while the pass is blocked: the worker holds the write lock from before the watcher pass reaches its first statement until the pass has had time to fail.
#[CoversClass(ChangedHeads::class)]
#[UsesClass(FindChangedPullRequests::class)]
#[UsesClass(SeenListings::class)]
#[UsesClass(SeenChange::class)]
#[UsesClass(PendingHeads::class)]
#[UsesClass(WatcherLedger::class)]
#[UsesClass(ChangesHandedToIntakt::class)]
#[UsesClass(QueuePushedHead::class)]
#[UsesClass(ForgetClosedHeads::class)]
final class ChangedHeadsOnSqliteTest extends KernelTestCase
{
    private const string WORKER_HOLDS_THE_LOCK = 'worker-holds-the-lock';
    private const string PASSING = 'passing';

    private EntityManagerInterface $entities;

    public function testAWatcherPassWaitsForAnotherWriterAndRecordsItsListingAfterTheRelease(): void
    {
        $params = $this->entities->getConnection()->getParams();
        $worker = SecondProcess::forked(static function (SecondProcess $worker) use ($params): string {
            $connection = DriverManager::getConnection($params);
            $connection->beginTransaction();
            $connection->executeStatement('DELETE FROM watcher_pending_head WHERE 1 = 0');
            $worker->mark(self::WORKER_HOLDS_THE_LOCK);
            $worker->waitFor(self::PASSING);
            usleep(500_000);
            $connection->commit();

            return 'committed';
        });
        $worker->waitFor(self::WORKER_HOLDS_THE_LOCK);
        $firstStatement = new FirstStatementOfATransaction(static fn () => $worker->mark(self::PASSING));
        $configuration = new Configuration();
        $configuration->setMiddlewares([new Middleware($firstStatement)]);
        $entities = new EntityManager(DriverManager::getConnection($params, $configuration), $this->entities->getConfiguration());

        try {
            $this->changedHeads($entities)->enqueue('alpha');
        } catch (Throwable $failure) {
            $worker->abandon();

            throw $failure;
        }

        $this->entities->clear();
        self::assertSame(
            ['committed', 1, 'UPDATE watcher_seen_change SET queued_head = queued_head WHERE 1 = 0'],
            [$worker->outcome(), $this->entities->getRepository(SeenChange::class)->count(['project' => 'alpha']), $firstStatement->first()],
        );
    }

    public function testAPendingHeadThatKeptItsRowCostsTheRecheckNoLedgerReadNorRoundLookup(): void
    {
        $ledger = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);
        $queries = self::getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $queries);
        $changedHeads = $this->changedHeads($this->entities, $ledger);
        $changedHeads->enqueue('alpha');
        $head = RecordedForge::change('7', 'b', '2026-11-02T09:00:00Z');
        $appended = $ledger->append(new LedgerEvent(LedgerEventKind::HeadPending, json_encode(['project' => 'alpha', 'change' => $head->id->value, 'head' => $head->head->hash, 'read_again_at' => '2026-11-02T09:59:00+00:00'], JSON_THROW_ON_ERROR), WatcherLineSubject::of('alpha', $head->id->value)));
        self::assertTrue($appended->succeeded());
        $queries->reset();

        $changedHeads->enqueue('alpha');

        $statements = array_column($queries->getData()['default'] ?? [], 'sql');
        self::assertSame(1, $this->entities->getRepository(PendingHead::class)->count(['project' => 'alpha']));
        // One ledger read stays, because the reopening check reads every open pull request.
        self::assertSame(1, substr_count(implode("\n", $statements), 'FROM ledger_event'));
        self::assertDoesNotMatchRegularExpression('/\bFROM watcher_started_round\b.+\.head = \?/', implode("\n", $statements));
    }

    protected function setUp(): void
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        $this->entities = $entities;
        EmptyDatabase::rowsIn(self::getContainer());
        $connection = $entities->getConnection();

        if (!$connection->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('Only SQLite takes one write lock for the whole database.');
        }

        // Rollback journal mode, because a new database file starts in it and the install that failed ran in it.
        self::assertSame('delete', $connection->fetchOne('PRAGMA journal_mode=DELETE'));
    }

    private function changedHeads(EntityManagerInterface $entities, Ledger $ledger = new InMemoryLedger()): ChangedHeads
    {
        $clock = new MockClock('2026-11-02T10:00:00+00:00');
        $logger = new RecordingLogger();
        $forge = new RecordedForge();
        $forge->opens('alpha', RecordedForge::change('7', 'b', '2026-11-02T09:00:00Z'));
        $find = new FindChangedPullRequests($forge, new SeenListings($entities, new LockFactory(new InMemoryStore())), $logger);
        $handedToIntakt = new ChangesHandedToIntakt(new InMemoryLedger(), new WatcherLedger(new InMemoryLedger()), self::createStub(ChangeAuthorship::class), $logger, new RecordingCommandBus());

        return new ChangedHeads(
            $find,
            new PendingHeads($entities, $clock),
            new WatcherLedger($ledger),
            $entities->getConnection(),
            $handedToIntakt,
            new QueuePushedHead(new ReviewLaneHeads($entities), $clock, $logger, new NothingLands()),
            new ForgetClosedHeads(new ClosedChangeHeads($entities), $logger),
            new ReviewSlots($entities, new LockFactory(new InMemoryStore()), 10, new StalledRounds(), new DeployAdmission()),
            new StartedRounds($entities, new PendingHeads($entities, $clock), new DiscardedRounds(new RecordingCommandBus(), $logger)),
            $clock,
        );
    }
}
