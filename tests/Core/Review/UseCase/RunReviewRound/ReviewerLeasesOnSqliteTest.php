<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\NoActiveTransaction;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerLeases;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerNotFound;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\UsageLedger;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\UsageReservation;
use Intakt\Plugin\Vendor\Contract\UsageNotRecorded;
use Intakt\Tests\Support\KernelTestCase;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection as QueueConnection;
use Symfony\Component\Uid\Uuid;

// A competing reader in rollback journal mode refuses the commit of a lease write, as a busy install does; the refusal is immediate because the busy timeout is zero.
#[Group('persistence')]
#[CoversClass(ReviewerLeases::class)]
final class ReviewerLeasesOnSqliteTest extends KernelTestCase
{
    private RoundFixture $fixture;
    private Connection $reader;

    public function testAReviewerLeaseLeavesNoNativeTransactionOpenAfterARefusedCommit(): void
    {
        $reviewer = $this->takenReviewer();
        $this->readerHoldsASnapshot();

        try {
            $this->fixture->leases($this->fixture->entities)->recordFailure($reviewer, 'the vendor failed');
            self::fail('The commit should have been refused.');
        } catch (NoActiveTransaction) {
            self::assertSame(0, $this->connection()->getTransactionNestingLevel());
            self::assertFalse($this->native()->inTransaction());
        }

        $this->reader->executeStatement('ROLLBACK');
        self::assertSame(1, $this->reader->executeStatement('UPDATE round_reviewer SET interruptions = interruptions WHERE id = ?', [$reviewer->id()->toBinary()]));
        self::assertSame(ReviewerState::Running, $this->fixture->reviewer($reviewer->id()->toRfc4122())->state());
    }

    public function testALeaseOperationAfterARefusedCommitCommitsOnceAndPollsLeaveNoTransactionOpen(): void
    {
        $reviewer = $this->takenReviewer();
        $queue = new QueueConnection(['table_name' => 'messenger_messages', 'auto_setup' => false], $this->connection());
        $queue->setup();
        $queue->get();
        $this->readerHoldsASnapshot();

        try {
            $this->fixture->leases($this->fixture->entities)->recordFailure($reviewer, 'the vendor failed');
        } catch (NoActiveTransaction) {
            $this->reader->executeStatement('ROLLBACK');
        }

        $this->fixture->leases($this->fixture->entities)->recordFailure($reviewer, 'the vendor failed');
        $queue->get();
        $queue->get();

        self::assertSame(0, $this->connection()->getTransactionNestingLevel());
        self::assertFalse($this->native()->inTransaction());
        self::assertSame(1, $this->reader->executeStatement('UPDATE round_reviewer SET interruptions = interruptions WHERE id = ?', [$reviewer->id()->toBinary()]));
        self::assertSame('the vendor failed', $this->fixture->reviewer($reviewer->id()->toRfc4122())->failure());
        self::assertEquals(1, $this->reader->fetchOne('SELECT COUNT(*) FROM ledger_event WHERE kind = ?', [LedgerEventKind::ReviewerFailed->value]));
        self::assertSame('the vendor failed', $this->reader->fetchOne('SELECT failure FROM round_reviewer WHERE id = ?', [$reviewer->id()->toBinary()]));
    }

    public function testANestedLeaseFailureLeavesTheCallersTransactionAndWorkIntact(): void
    {
        $reviewer = $this->takenReviewer();
        $connection = $this->connection();
        $connection->beginTransaction();
        $connection->executeStatement('UPDATE round_reviewer SET interruptions = 7 WHERE id = ?', [$reviewer->id()->toBinary()]);

        try {
            $this->fixture->leases($this->fixture->entities)->take(Uuid::v7()->toRfc4122());
            self::fail('The reviewer does not exist.');
        } catch (ReviewerNotFound) {
            self::assertSame(1, $connection->getTransactionNestingLevel());
            self::assertTrue($this->native()->inTransaction());
        }

        $connection->commit();
        self::assertEquals(7, $connection->fetchOne('SELECT interruptions FROM round_reviewer WHERE id = ?', [$reviewer->id()->toBinary()]));
    }

    public function testAThrownLeaseBodyRollsBackAndKeepsItsOwnFailure(): void
    {
        $this->takenReviewer();

        try {
            $this->fixture->leases($this->fixture->entities)->recordBlocked(Uuid::v7()->toRfc4122());
            self::fail('The reviewer does not exist.');
        } catch (ReviewerNotFound) {
            self::assertSame(0, $this->connection()->getTransactionNestingLevel());
            self::assertFalse($this->native()->inTransaction());
        }
    }

    public function testALeaseRecordsAFailureAfterTheCommitOfASettledUsageEndWasRefused(): void
    {
        $this->assertALeaseRecordsAFailureAfter(static fn (UsageLedger $usage, UsageReservation $call) => $usage->settleReported($call, [new TokenUsage(promptTokens: 3, completionTokens: 1)], null));
    }

    public function testALeaseRecordsAFailureAfterTheCommitOfAnUnsettledUsageEndWasRefused(): void
    {
        $this->assertALeaseRecordsAFailureAfter(static fn (UsageLedger $usage, UsageReservation $call) => $usage->leaveUnsettled($call, new RuntimeException('the call failed')));
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
        $connection = $this->connection();

        if (!$connection->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('Only SQLite keeps a native transaction open after a refused commit.');
        }

        // Rollback journal mode, because there a reader blocks the commit of a writer; WAL would let both go on.
        self::assertSame('delete', $connection->fetchOne('PRAGMA journal_mode=DELETE'));
        $connection->executeStatement('PRAGMA busy_timeout=0');
        $this->reader = DriverManager::getConnection($connection->getParams());
        $this->reader->executeStatement('PRAGMA busy_timeout=0');
    }

    protected function tearDown(): void
    {
        if (isset($this->reader)) {
            $this->reader->close();
        }

        parent::tearDown();
    }

    /**
     * @param Closure(UsageLedger, UsageReservation): void $end
     */
    private function assertALeaseRecordsAFailureAfter(Closure $end): void
    {
        $reviewer = $this->takenReviewer();
        $usage = new UsageLedger(self::getContainer()->get(Ledger::class), new MockClock('2026-10-30 12:00:00', 'UTC'), new NullLogger(), self::getContainer()->get('serializer.stored'));
        $this->readerHoldsASnapshot();

        try {
            $end($usage, new UsageReservation(Uuid::v7()->toRfc4122()));
            self::fail('The commit should have been refused.');
        } catch (UsageNotRecorded) {
            $this->reader->executeStatement('ROLLBACK');
        }

        $this->fixture->leases($this->fixture->entities)->recordFailure($reviewer, 'the vendor failed');

        self::assertFalse($this->native()->inTransaction());
        self::assertSame('the vendor failed', $this->reader->fetchOne('SELECT failure FROM round_reviewer WHERE id = ?', [$reviewer->id()->toBinary()]));
        self::assertEquals(0, $this->reader->fetchOne('SELECT COUNT(*) FROM ledger_event WHERE kind = ?', [LedgerEventKind::UsageRecorded->value]));
    }

    private function takenReviewer(): RoundReviewer
    {
        $this->fixture->start(1);

        return $this->fixture->leases($this->fixture->entities)->take($this->fixture->bus->messages[0]->reviewerId);
    }

    private function readerHoldsASnapshot(): void
    {
        $this->reader->executeStatement('BEGIN');
        $this->reader->fetchOne('SELECT COUNT(*) FROM round_reviewer');
    }

    private function connection(): Connection
    {
        return $this->fixture->entities->getConnection();
    }

    private function native(): PDO
    {
        $native = $this->connection()->getNativeConnection();
        self::assertInstanceOf(PDO::class, $native);

        return $native;
    }
}
