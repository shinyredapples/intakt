<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerLeases;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

// Two connections rather than two threads, because only a commit forced between one worker's read of its row and its write reproduces the stale snapshot SQLite refuses to write from; the first worker's ledger is its own, so the refusal surfaces at the row's own write and not at a ledger on the other connection.
#[Group('persistence')]
#[CoversClass(ReviewerLeases::class)]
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
        $fixture->leases(new EntityManager($connection, $fixture->entities->getConfiguration()), new InMemoryLedger())->recordInterrupted($firstAttempt);

        self::assertSame([ReviewerState::Interrupted, ReviewerState::Interrupted], [$fixture->reviewer($first->reviewerId)->state(), $fixture->reviewer($second->reviewerId)->state()]);
        self::assertSame([1, 1], [$fixture->reviewer($first->reviewerId)->interruptions(), $fixture->reviewer($second->reviewerId)->interruptions()]);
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
