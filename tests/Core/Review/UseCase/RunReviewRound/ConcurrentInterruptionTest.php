<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManager;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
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
    private BeforeFirstAppendOf $ledger;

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

    // The worker's own entity manager writes the ledger, as on an install, so the stale snapshot is refused at the ledger's flush; the ledger's reset reopens that manager and the next transaction stores both rows.
    public function testAnInterruptionOnTheRealLedgerIsStoredWhenAnotherReviewerCommitsBeforeItsAppend(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        [$first, $second] = $this->interruptBothWithTheSecondBeforeTheFirstAppend($fixture);

        self::assertSame([ReviewerState::Interrupted, ReviewerState::Interrupted], [$fixture->reviewer($first)->state(), $fixture->reviewer($second)->state()]);
        self::assertCount(1, iterator_to_array($fixture->ledger()->readOfKind(LedgerEventKind::StepInterrupted), false));
        self::assertCount(1, iterator_to_array($fixture->ledger()->readOfKind(LedgerEventKind::OutageBegan), false));
    }

    public function testOnSqliteTheFirstAppendOfAnInterruptionMeetsALockTimeoutAndTheNextTransactionStoresIt(): void
    {
        $fixture = new RoundFixture(self::getContainer());

        if (!$fixture->entities->getConnection()->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('Only SQLite refuses a write after a snapshot another connection made stale.');
        }

        $this->interruptBothWithTheSecondBeforeTheFirstAppend($fixture);

        self::assertSame(['the event was not stored: '.LockWaitTimeoutException::class], $this->ledger->failures);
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

    /**
     * @return array{string, string}
     */
    private function interruptBothWithTheSecondBeforeTheFirstAppend(RoundFixture $fixture): array
    {
        $fixture->useWalOnSqlite();
        $fixture->start(2);
        [$first, $second] = $fixture->bus->messages;
        $firstAttempt = $fixture->leases($fixture->entities)->take($first->reviewerId);
        $other = new EntityManager(DriverManager::getConnection($fixture->entities->getConnection()->getParams()), $fixture->entities->getConfiguration());
        $otherLeases = $fixture->leases($other, new InMemoryLedger());
        $secondAttempt = $otherLeases->take($second->reviewerId);
        $this->ledger = new BeforeFirstAppendOf($fixture->ledger(), LedgerEventKind::OutageBegan, static fn () => $otherLeases->recordInterrupted($secondAttempt));

        $fixture->leases($fixture->entities, $this->ledger)->recordInterrupted($firstAttempt);

        return [$first->reviewerId, $second->reviewerId];
    }
}
