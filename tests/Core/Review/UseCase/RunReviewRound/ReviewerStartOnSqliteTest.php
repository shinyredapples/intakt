<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Closure;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManager;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Infrastructure\DoctrineLedger;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerLeases;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Core\Review\UseCase\RunReviewRound\RoundLedger;
use Intakt\Tests\Support\FirstStatementOfATransaction;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\SecondProcess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Throwable;

// Two processes on one database file, as two workers of an install, because the lock holder must release the lock independently while the starting worker waits; the round is opened before the lock is held, because the opening takes the lock its own way.
#[Group('persistence')]
#[CoversClass(ReviewerLeases::class)]
#[UsesClass(ReviewWithReviewerHandler::class)]
#[UsesClass(RoundLedger::class)]
#[UsesClass(DoctrineLedger::class)]
final class ReviewerStartOnSqliteTest extends KernelTestCase
{
    private const string WRITE_LOCK_FIRST = 'UPDATE round_reviewer SET interruptions = interruptions WHERE 1 = 0';
    private const string HOLDS_THE_LOCK = 'holds-the-lock';
    private const string RELEASE = 'release';
    private const float HOLD_SECONDS = 0.5;

    private RoundFixture $fixture;

    public function testAReviewerStartsOnceAnotherWorkerReleasesTheWriteLock(): void
    {
        $round = $this->fixture->start(1);
        $message = $this->fixture->bus->messages[0];

        $firstStatement = $this->whileAnotherWorkerHoldsTheWriteLock(function (FirstStatementOfATransaction $statements) use ($message): void {
            $entities = $this->workerEntities($statements);
            $this->fixture->worker($entities, new VerdictPerRole(), $this->ledgerOn($entities))($message);
        });

        self::assertStringStartsWith(self::WRITE_LOCK_FIRST, $firstStatement);
        self::assertSame([$message->reviewerId], $this->startedReviewersOf($round->id()->toRfc4122()));
    }

    public function testAReviewerWhoseSessionWasLostStartsOverOnceAnotherWorkerReleasesTheWriteLock(): void
    {
        $round = $this->fixture->start(1);
        $reviewerId = $this->fixture->bus->messages[0]->reviewerId;
        $attempt = $this->fixture->leases($this->fixture->entities)->take($reviewerId);

        $firstStatement = $this->whileAnotherWorkerHoldsTheWriteLock(function (FirstStatementOfATransaction $statements) use ($attempt): void {
            $entities = $this->workerEntities($statements);
            $this->fixture->leases($entities, $this->ledgerOn($entities))->restartAfterLostSession($attempt);
        });

        self::assertStringStartsWith(self::WRITE_LOCK_FIRST, $firstStatement);
        self::assertSame([$reviewerId, $reviewerId], $this->startedReviewersOf($round->id()->toRfc4122()));
        self::assertTrue($this->fixture->reviewer($reviewerId)->hasRestarted());
    }

    public function testAReviewerIsHandedBackOnceAnotherWorkerReleasesTheWriteLock(): void
    {
        $this->fixture->start(1);
        $reviewerId = $this->fixture->bus->messages[0]->reviewerId;
        $attempt = $this->fixture->leases($this->fixture->entities)->take($reviewerId);

        $firstStatement = $this->whileAnotherWorkerHoldsTheWriteLock(function (FirstStatementOfATransaction $statements) use ($attempt): void {
            $this->fixture->leases($this->workerEntities($statements))->handBack($attempt);
        });

        self::assertStringStartsWith(self::WRITE_LOCK_FIRST, $firstStatement);
        self::assertSame(ReviewerState::Queued, $this->fixture->reviewer($reviewerId)->state());
    }

    public function testAReviewerOfAFailedMessageIsBlockedOnceAnotherWorkerReleasesTheWriteLock(): void
    {
        $this->fixture->start(1);
        $reviewerId = $this->fixture->bus->messages[0]->reviewerId;

        $firstStatement = $this->whileAnotherWorkerHoldsTheWriteLock(function (FirstStatementOfATransaction $statements) use ($reviewerId): void {
            $entities = $this->workerEntities($statements);
            $this->fixture->leases($entities, $this->ledgerOn($entities))->recordBlocked($reviewerId);
        });

        self::assertStringStartsWith(self::WRITE_LOCK_FIRST, $firstStatement);
        self::assertSame(ReviewerState::Blocked, $this->fixture->reviewer($reviewerId)->state());
    }

    public function testAFinishedReviewerIsReadWithoutWaitingForTheWriteLock(): void
    {
        $this->fixture->start(1);
        $reviewerId = $this->fixture->bus->messages[0]->reviewerId;
        $this->fixture->leases($this->fixture->entities)->recordBlocked($reviewerId);
        $holder = $this->anotherWorkerHoldingTheWriteLock();

        try {
            $statements = new FirstStatementOfATransaction(static function (): void {});
            $finished = $this->fixture->leases($this->workerEntities($statements))->take($reviewerId);
            $holder->mark(self::RELEASE);
        } catch (Throwable $failure) {
            $holder->abandon();

            throw $failure;
        }

        self::assertSame('released', $holder->outcome());
        self::assertSame(ReviewerState::Blocked, $finished->state());
        self::assertStringStartsNotWith(self::WRITE_LOCK_FIRST, $statements->first());
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
        $connection = $this->fixture->entities->getConnection();

        if (!$connection->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('Only SQLite takes one write lock for the whole database.');
        }

        // Rollback journal mode, because a new database file starts in it and the install that failed ran in it.
        self::assertSame('delete', $connection->fetchOne('PRAGMA journal_mode=DELETE'));
    }

    private function workerEntities(FirstStatementOfATransaction $statements): EntityManager
    {
        $connection = DriverManager::getConnection($this->fixture->entities->getConnection()->getParams(), new Configuration()->setMiddlewares([new Middleware($statements)]));

        return new EntityManager($connection, $this->fixture->entities->getConfiguration());
    }

    // The worker's own entity manager writes the ledger, as on an install, so the start and its event share one transaction.
    private function ledgerOn(EntityManager $entities): Ledger
    {
        $registry = self::createStub(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($entities);

        return new DoctrineLedger($registry, $this->fixture->clock);
    }

    // The holder releases the lock a moment after the worker's first transaction sent its first statement, so the worker meets the held lock and must wait for it.
    /**
     * @param Closure(FirstStatementOfATransaction): void $work
     */
    private function whileAnotherWorkerHoldsTheWriteLock(Closure $work): string
    {
        $holder = $this->anotherWorkerHoldingTheWriteLock();

        try {
            $statements = new FirstStatementOfATransaction(static fn () => $holder->mark(self::RELEASE));
            $work($statements);
        } catch (Throwable $failure) {
            $holder->abandon();

            throw $failure;
        }

        self::assertSame('released', $holder->outcome());

        return $statements->first();
    }

    private function anotherWorkerHoldingTheWriteLock(): SecondProcess
    {
        $params = $this->fixture->entities->getConnection()->getParams();
        $holder = SecondProcess::forked(static function (SecondProcess $holder) use ($params): string {
            $connection = DriverManager::getConnection($params);
            $connection->executeStatement('BEGIN IMMEDIATE');
            $holder->mark(self::HOLDS_THE_LOCK);
            $holder->waitFor(self::RELEASE);
            usleep((int) (self::HOLD_SECONDS * 1e6));
            $connection->executeStatement('ROLLBACK');

            return 'released';
        });
        $holder->waitFor(self::HOLDS_THE_LOCK);

        return $holder;
    }

    /**
     * @return list<string>
     */
    private function startedReviewersOf(string $round): array
    {
        $started = iterator_to_array($this->fixture->ledger()->readOfKindAbout(LedgerEventKind::ReviewerStarted, $round), false);

        return array_map(static function (RecordedEvent $event): string {
            /** @var array{reviewer: string} $payload */
            $payload = json_decode($event->event->payload, true, flags: JSON_THROW_ON_ERROR);

            return $payload['reviewer'];
        }, $started);
    }
}
