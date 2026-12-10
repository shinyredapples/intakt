<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Review\Contract\QueuedRound;
use Intakt\Core\Watcher\Domain\StartedRound;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\DiscardedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\PendingHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StartedRounds;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordedForge;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordingLogger;
use Intakt\Tests\Support\FirstStatementOfATransaction;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\SecondProcess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;
use Throwable;

// Two processes on one database file, as the watcher and a worker of an install, because the lock holder must commit independently while the start is blocked; the worker holds the write lock from before the start until the start has had time to fail.
#[CoversClass(StartedRounds::class)]
#[UsesClass(PendingHeads::class)]
#[UsesClass(DiscardedRounds::class)]
#[UsesClass(StartedRound::class)]
#[UsesClass(QueuedRound::class)]
final class StartedRoundsOnSqliteTest extends KernelTestCase
{
    private const string WORKER_HOLDS_THE_LOCK = 'worker-holds-the-lock';
    private const string STARTING = 'starting';

    private EntityManagerInterface $entities;

    public function testARoundStartsWhileAnotherWorkerWrites(): void
    {
        $params = $this->entities->getConnection()->getParams();
        $worker = SecondProcess::forked(static function (SecondProcess $worker) use ($params): string {
            $connection = DriverManager::getConnection($params);
            $connection->beginTransaction();
            $connection->executeStatement('DELETE FROM watcher_pending_head WHERE 1 = 0');
            $worker->mark(self::WORKER_HOLDS_THE_LOCK);
            $worker->waitFor(self::STARTING);
            usleep(500_000);
            $connection->commit();

            return 'committed';
        });
        $worker->waitFor(self::WORKER_HOLDS_THE_LOCK);
        $firstStatement = new FirstStatementOfATransaction(static fn () => $worker->mark(self::STARTING));
        $configuration = new Configuration();
        $configuration->setMiddlewares([new Middleware($firstStatement)]);
        $entities = new EntityManager(DriverManager::getConnection($params, $configuration), $this->entities->getConfiguration());

        try {
            new StartedRounds($entities, new PendingHeads($entities, new MockClock('2026-11-02T10:00:00+00:00')), new DiscardedRounds(new RecordingCommandBus(), new RecordingLogger()))
                ->startOnce('alpha', RecordedForge::change('7', 'b', '2026-11-02T09:00:00Z'), static fn (): QueuedRound => RecordingCommandBus::queued(1));
        } catch (Throwable $failure) {
            $worker->abandon();

            throw $failure;
        }

        self::assertSame(['committed', 1, 'UPDATE watcher_started_round SET stale = stale WHERE 1 = 0'], [$worker->outcome(), $this->entities->getRepository(StartedRound::class)->count([]), $firstStatement->first()]);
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
}
