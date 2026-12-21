<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\VerdictUnreadable;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\UseCase\RunReviewRound\PendingReviewerEnd;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerLeases;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Core\Review\UseCase\RunReviewRound\VerdictStoreLocked;
use Intakt\Plugin\Vendor\Contract\NoProviderLeft;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Throwable;

// Two connections rather than two threads, because only a commit forced between the first worker's read of its row and its write reproduces the order in which two reviewers of the demo met on SQLite.
#[Group('persistence')]
#[CoversClass(ReviewerLeases::class)]
#[CoversClass(ReviewWithReviewerHandler::class)]
final class ConcurrentVerdictStoreTest extends KernelTestCase
{
    private RoundFixture $fixture;
    private VerdictPerRole $first;
    private VerdictPerRole $second;
    private SecondWorker $other;
    private BeforeFirstAppendOf $ledger;
    private ?VerdictStoreLocked $locked = null;

    public function testTwoVerdictsStoredAtOnceAreBothStoredWithOneCallToEachReviewer(): void
    {
        $round = $this->storeBothResultsAtOnce();

        self::assertSame([1, 1], [$this->first->calls, $this->second->calls]);
        self::assertSame([ReviewerState::Verdict, ReviewerState::Verdict], [$this->stateOf(0), $this->stateOf(1)]);
        self::assertSame([LedgerEventKind::ReviewStarted, LedgerEventKind::ReviewerStarted, LedgerEventKind::VerdictReceived, LedgerEventKind::ReviewerFindingsRecorded, LedgerEventKind::ReviewerFindingsRecorded], $this->fixture->ledgerKinds());
        self::assertSame([LedgerEventKind::ReviewerStarted, LedgerEventKind::VerdictReceived], $this->other->ledger->kinds());
        self::assertSame(RoundState::Complete, $this->fixture->round($round)->state());
    }

    public function testOnSqliteTheFirstStoreMeetsALockTimeoutAndItsRedeliveryStoresTheVerdict(): void
    {
        if (!$this->fixture->entities->getConnection()->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('Only SQLite refuses a write after a snapshot another connection made stale.');
        }

        $this->storeBothResultsAtOnce();

        self::assertSame(['the event was not stored: '.LockWaitTimeoutException::class], $this->ledger->failures);
        self::assertSame(1, $this->locked?->pending->stores);
        self::assertSame(1, $this->first->calls);
    }

    #[DataProvider('endsOfTheFirstReviewer')]
    public function testOnSqliteAFailureOrBlockWhoseStoreMeetsALockTimeoutIsRecordedOnceOnItsRedeliveryWithOneCall(Throwable $ended, LedgerEventKind $kind, PendingReviewerEnd $end, ReviewerState $state): void
    {
        if (!$this->fixture->entities->getConnection()->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('Only SQLite refuses a write after a snapshot another connection made stale.');
        }

        $this->first = new VerdictPerRole(failure: $ended);
        $round = $this->storeBothResultsAtOnce($kind);

        self::assertSame(['the event was not stored: '.LockWaitTimeoutException::class], $this->ledger->failures);
        self::assertEquals($end, $this->locked?->pending->review);
        self::assertSame([1, 1], [$this->first->calls, $this->second->calls]);
        self::assertSame([$state, ReviewerState::Verdict], [$this->stateOf(0), $this->stateOf(1)]);
        self::assertCount(1, array_filter($this->fixture->ledgerKinds(), static fn (LedgerEventKind $recorded): bool => $kind === $recorded));
        self::assertSame(RoundState::Complete, $this->fixture->round($round)->state());
    }

    /**
     * @return iterable<string, array{Throwable, LedgerEventKind, PendingReviewerEnd, ReviewerState}>
     */
    public static function endsOfTheFirstReviewer(): iterable
    {
        yield 'a failure' => [VerdictUnreadable::becauseKeySafe('the answer named no decision.'), LedgerEventKind::ReviewerFailed, PendingReviewerEnd::failed(VerdictUnreadable::IN_WORDS.': the answer named no decision.'), ReviewerState::Failed];
        yield 'a block' => [new NoProviderLeft('Every provider of the tier is out: anthropic for 300 s.', new RuntimeException('every provider answered 529')), LedgerEventKind::ReviewerBlocked, PendingReviewerEnd::blocked('Every provider of the tier is out: anthropic for 300 s.'), ReviewerState::Blocked];
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
        $this->fixture->useWalOnSqlite();
        $this->first = new VerdictPerRole();
        $this->second = new VerdictPerRole();
    }

    private function storeBothResultsAtOnce(LedgerEventKind $firstEnd = LedgerEventKind::VerdictReceived): string
    {
        $round = $this->fixture->start(2)->id()->toRfc4122();
        [$mine, $theirs] = $this->fixture->bus->messages;
        $this->other = $this->fixture->secondWorker($this->second);
        $this->ledger = new BeforeFirstAppendOf($this->fixture->ledger(), $firstEnd, fn () => ($this->other->handler)($theirs));

        try {
            $this->fixture->worker($this->fixture->entities, $this->first, $this->ledger)($mine);
        } catch (VerdictStoreLocked $locked) {
            // As RetryVerdictStore sends the message back: with the answer, so the redelivery stores it without calling the reviewer.
            $this->locked = $locked;
            $this->fixture->worker($this->fixture->entities, $this->first, $this->fixture->ledger())($mine, null, $locked->pending);
        }

        return $round;
    }

    private function stateOf(int $message): ReviewerState
    {
        return $this->fixture->reviewer($this->fixture->bus->messages[$message]->reviewerId)->state();
    }
}
