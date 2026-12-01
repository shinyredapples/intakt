<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerLeases;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerMoves;
use Intakt\Core\Review\UseCase\RunReviewRound\RoundLedger;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

// Another reviewer of the round commits between this worker's read of its row and its write, which on SQLite makes the snapshot stale; the write must start over in a new transaction, as a result does.
#[Group('persistence')]
#[CoversClass(ReviewerLeases::class)]
#[UsesClass(ReviewerMoves::class)]
#[UsesClass(RoundLedger::class)]
final class ConcurrentSessionWriteTest extends KernelTestCase
{
    public function testTheSessionIdIsStoredWhenAnotherReviewerCommitsBetweenItsReadAndItsWrite(): void
    {
        [$fixture, $first, $writer] = $this->withAnotherReviewerCommittingMeanwhile();

        $writer->recordAgentSession($first, 'session-1', 'claude_code.default');

        $stored = $fixture->reviewer($first->id()->toRfc4122());
        self::assertSame(['session-1', 'claude_code.default'], [$stored->agentSessionId(), $stored->agentSessionAccount()]);
    }

    public function testTheRestartAfterALostSessionIsStoredWhenAnotherReviewerCommitsBetweenItsReadAndItsWrite(): void
    {
        [$fixture, $first, $writer] = $this->withAnotherReviewerCommittingMeanwhile();

        $writer->restartAfterLostSession($first);

        self::assertTrue($fixture->reviewer($first->id()->toRfc4122())->hasRestarted());
    }

    /**
     * @return array{RoundFixture, RoundReviewer, ReviewerLeases}
     */
    private function withAnotherReviewerCommittingMeanwhile(): array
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

        return [$fixture, $firstAttempt, $fixture->leases(new EntityManager($connection, $fixture->entities->getConfiguration()), new InMemoryLedger())];
    }
}
