<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Infrastructure\DoctrineLedger;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerLeases;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

// Two connections rather than two threads, because only a commit forced between one worker's read of its row and its write reproduces the stale snapshot SQLite refuses to write from; the first worker's ledger writes on its own connection, so an interruption's ledger flush meets that snapshot as a real worker's would.
#[Group('persistence')]
#[CoversClass(ReviewerLeases::class)]
#[UsesClass(DoctrineLedger::class)]
final class ConcurrentInterruptionTest extends KernelTestCase
{
    public function testAnInterruptionIsStoredWhenAnotherReviewerCommitsBetweenItsReadAndItsWrite(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $fixture->useWalOnSqlite();
        $fixture->start(2);
        [$first, $second] = $fixture->bus->messages;
        $leases = $fixture->leases($fixture->entities);
        $firstAttempt = $leases->take($first->reviewerId);
        $secondAttempt = $leases->take($second->reviewerId);

        $meanwhile = new AfterFirstLookAt('round_reviewer', static fn () => $leases->recordInterrupted($secondAttempt));
        $connection = DriverManager::getConnection($fixture->entities->getConnection()->getParams(), new Configuration()->setMiddlewares([$meanwhile]));
        $worker = new EntityManager($connection, $fixture->entities->getConfiguration());
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($worker);
        $registry->method('resetManager')->willReturn($worker);
        $fixture->leases($worker, new DoctrineLedger($registry, $fixture->clock))->recordInterrupted($firstAttempt);

        self::assertSame([ReviewerState::Interrupted, ReviewerState::Interrupted], [$fixture->reviewer($first->reviewerId)->state(), $fixture->reviewer($second->reviewerId)->state()]);
        self::assertSame([1, 1], [$fixture->reviewer($first->reviewerId)->interruptions(), $fixture->reviewer($second->reviewerId)->interruptions()]);
        self::assertCount(2, iterator_to_array($fixture->ledger()->readOfKind(LedgerEventKind::StepInterrupted), false));
    }

    public function testAFinishedReviewerIsReadWhileAnotherReviewerCommits(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $fixture->useWalOnSqlite();
        $fixture->start(2);
        [$first, $second] = $fixture->bus->messages;
        $leases = $fixture->leases($fixture->entities);
        $leases->recordBlocked($first->reviewerId);
        $secondAttempt = $leases->take($second->reviewerId);

        $meanwhile = new AfterFirstLookAt('round_reviewer', static fn () => $leases->recordInterrupted($secondAttempt));
        $connection = DriverManager::getConnection($fixture->entities->getConnection()->getParams(), new Configuration()->setMiddlewares([$meanwhile]));
        $finished = $fixture->leases(new EntityManager($connection, $fixture->entities->getConfiguration()))->take($first->reviewerId);

        self::assertSame(ReviewerState::Blocked, $finished->state());
        self::assertSame(ReviewerState::Interrupted, $fixture->reviewer($second->reviewerId)->state());
    }
}
