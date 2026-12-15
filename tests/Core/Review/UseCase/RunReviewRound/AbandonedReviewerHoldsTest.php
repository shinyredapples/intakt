<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Types;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\Domain\ReviewerTransition;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\UseCase\RunReviewRound\AbandonedReviewerHolds;
use Intakt\Core\Review\UseCase\RunReviewRound\HoldNotOnTheQueue;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerLeases;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerMoves;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerStillHeld;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Core\Review\UseCase\RunReviewRound\RoundLedger;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use ReflectionClass;
use stdClass;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\UuidV7;

// The clock never moves here, so a reviewer taken again at once proves its hold ended without waiting out the ceiling.
#[Group('persistence')]
#[CoversClass(AbandonedReviewerHolds::class)]
#[CoversClass(ReviewerLeases::class)]
#[CoversClass(RoundReviewer::class)]
#[CoversClass(HoldNotOnTheQueue::class)]
#[UsesClass(ReviewWithReviewerHandler::class)]
#[UsesClass(ReviewerMoves::class)]
#[UsesClass(ReviewRounds::class)]
#[UsesClass(RoundLedger::class)]
#[UsesClass(RoundState::class)]
#[UsesClass(ReviewerState::class)]
#[UsesClass(ReviewerTransition::class)]
#[UsesClass(ReviewerStillHeld::class)]
final class AbandonedReviewerHoldsTest extends KernelTestCase
{
    private RoundFixture $fixture;

    public function testAReviewerWhoseDeliveryWasGivenBackIsReviewedAgainAtOnceAndCompletesTheRound(): void
    {
        $round = $this->fixture->start(1);
        $message = $this->message();
        $this->fixture->takeAsDeliveryAndStop($message, '7');
        $vendor = new VerdictPerRole();

        $this->endHoldsOf($message, '7');
        $this->fixture->deliver($message, $vendor);

        $stored = $this->fixture->round($round->id()->toRfc4122());
        self::assertSame(1, $vendor->calls);
        self::assertSame(ReviewerState::Verdict, $stored->reviewers()[0]->state());
        self::assertSame(RoundState::Complete, $stored->state());
        self::assertSame([LedgerEventKind::ReviewStarted, LedgerEventKind::ReviewerStarted, LedgerEventKind::ReviewerStarted, LedgerEventKind::VerdictReceived, LedgerEventKind::ReviewerFindingsRecorded], $this->fixture->ledgerKinds());
    }

    public function testTheHoldOfAnotherDeliveryIsLeftToTheConsumerThatTookIt(): void
    {
        $this->fixture->start(1);
        $message = $this->message();
        $this->fixture->takeAsDeliveryAndStop($message, '7');

        $this->endHoldsOf($message, '8');

        $this->expectException(ReviewerStillHeld::class);
        $this->fixture->deliver($message, new VerdictPerRole());
    }

    public function testAHoldThatNamesNoDeliveryKeepsItsCeilingWhenADeliveryOfTheSameReviewerIsGivenBack(): void
    {
        $this->fixture->start(1);
        $message = $this->message();
        $this->fixture->takeAndStop($message);

        $this->endHoldsOf($message, '7');

        $this->expectException(ReviewerStillHeld::class);
        $this->fixture->deliver($message, new VerdictPerRole());
    }

    public function testASecondRecoveryOfTheOldDeliveryLeavesTheReplacementsHoldAlone(): void
    {
        $this->fixture->start(1);
        $message = $this->message();
        $this->fixture->takeAsDeliveryAndStop($message, '7');
        $this->endHoldsOf($message, '7');
        $this->fixture->takeAsDeliveryAndStop($message, '9');

        $this->endHoldsOf($message, '7');

        $this->expectException(ReviewerStillHeld::class);
        $this->fixture->deliver($message, new VerdictPerRole());
    }

    // An earlier-release consumer starts a new attempt (a new started_at and conversation_id) but knows nothing of hold_ended_at, so the ended hold of the attempt before stays stored beside its new attempt.
    public function testAnAttemptAnEarlierReleaseStartedAfterTheRecoveryKeepsItsHold(): void
    {
        $this->fixture->start(1);
        $message = $this->message();
        $this->fixture->takeAsDeliveryAndStop($message, '7');
        $this->endHoldsOf($message, '7');

        $this->startAsAnEarlierRelease('2026-10-30 12:05:00');

        $this->expectException(ReviewerStillHeld::class);
        $this->fixture->deliver($message, new VerdictPerRole());
    }

    // The fixture's clock stands still, so the earlier-release attempt starts in the very second the recovery ended the hold.
    public function testAnAttemptAnEarlierReleaseStartedInTheSecondOfTheRecoveryKeepsItsHold(): void
    {
        $this->fixture->start(1);
        $message = $this->message();
        $this->fixture->takeAsDeliveryAndStop($message, '7');
        $this->endHoldsOf($message, '7');

        $this->startAsAnEarlierRelease($this->storedStart());

        $this->expectException(ReviewerStillHeld::class);
        $this->fixture->deliver($message, new VerdictPerRole());
    }

    // An earlier-release consumer that takes a duplicate delivery starts a new attempt but leaves delivery_id naming the delivery of the attempt before, so a recovery of that delivery must not end the hold of the attempt running now.
    public function testAnAttemptAnEarlierReleaseStartedBeforeTheRecoveryOfTheOldDeliveryKeepsItsHold(): void
    {
        $this->fixture->start(1);
        $message = $this->message();
        $this->fixture->takeAsDeliveryAndStop($message, '7');
        $this->startAsAnEarlierRelease('2026-10-30 11:59:00');

        $this->endHoldsOf($message, '7');

        $this->expectException(ReviewerStillHeld::class);
        $this->fixture->deliver($message, new VerdictPerRole());
    }

    public function testAnAttemptAnEarlierReleaseStartedInTheSameSecondBeforeTheRecoveryOfTheOldDeliveryKeepsItsHold(): void
    {
        $this->fixture->start(1);
        $message = $this->message();
        $this->fixture->takeAsDeliveryAndStop($message, '7');
        $this->startAsAnEarlierRelease($this->storedStart());

        $this->endHoldsOf($message, '7');

        $this->expectException(ReviewerStillHeld::class);
        $this->fixture->deliver($message, new VerdictPerRole());
    }

    // The same delivery starts the reviewer over when its agent session is gone, so the recovery of that delivery must end the hold of the new attempt.
    public function testARecoveryEndsTheHoldOfTheAttemptItsDeliveryStartedOverAfterALostSession(): void
    {
        $this->fixture->start(1);
        $message = $this->message();
        $taken = $this->fixture->takeAsDeliveryAndStop($message, '7');
        self::assertNotNull($this->fixture->leases($this->fixture->entities)->restartAfterLostSession($taken));

        $this->endHoldsOf($message, '7');

        self::assertSame(ReviewerState::Blocked, $this->fixture->takeAsDeliveryAndStop($message, '9')->state());
    }

    // A clock that steps back between the take and the recovery stores an end before the start, which must still end the hold of that very attempt.
    public function testARecoveryAfterTheClockSteppedBackEndsTheHoldAtOnce(): void
    {
        $this->fixture->start(1);
        $message = $this->message();
        $this->fixture->takeAsDeliveryAndStop($message, '7');
        $this->fixture->clock->modify('-1 second');

        $this->endHoldsOf($message, '7');

        self::assertTrue($this->fixture->takeAsDeliveryAndStop($message, '9')->hasRestarted());
    }

    // A clock that steps back after the recovery puts the stored end in the future, which must not bring the ended hold back.
    public function testAHoldTheRecoveryEndedStaysEndedWhenTheClockStepsBackAfterIt(): void
    {
        $this->fixture->start(1);
        $message = $this->message();
        $this->fixture->takeAsDeliveryAndStop($message, '7');
        $this->endHoldsOf($message, '7');

        $this->fixture->clock->modify('-2 seconds');

        self::assertTrue($this->fixture->takeAsDeliveryAndStop($message, '9')->hasRestarted());
    }

    public function testAReviewerWhoseDeliveryWasAbandonedTwiceIsBlockedAsAWorkerStoppedTwice(): void
    {
        $round = $this->fixture->start(1);
        $message = $this->message();
        $this->fixture->takeAsDeliveryAndStop($message, '7');
        $this->endHoldsOf($message, '7');
        $this->fixture->takeAsDeliveryAndStop($message, '9');
        $this->endHoldsOf($message, '9');
        $vendor = new VerdictPerRole();

        $this->fixture->deliver($message, $vendor);

        $stored = $this->fixture->round($round->id()->toRfc4122());
        self::assertSame(0, $vendor->calls);
        self::assertSame(ReviewerState::Blocked, $stored->reviewers()[0]->state());
        self::assertSame('the worker stopped twice before the reviewer had a verdict', $stored->reviewers()[0]->failure());
    }

    public function testAMessageOfAnotherKindOrWithoutAReviewerIdEndsNoHold(): void
    {
        $this->fixture->start(1);
        $message = $this->message();
        $this->fixture->takeAsDeliveryAndStop($message, '7');

        $this->endHoldsOf(new stdClass(), '7');
        $this->endHoldsOf(new ReviewWithReviewer('not a reviewer id'), '7');

        $this->expectException(ReviewerStillHeld::class);
        $this->fixture->deliver($message, new VerdictPerRole());
    }

    // Built without its constructor, because that is how a body written by a release whose class had another shape decodes: with no reviewer id.
    public function testAReviewerMessageWhoseIdWasNeverSetEndsNoHoldAndDoesNotThrow(): void
    {
        $this->fixture->start(1);
        $message = $this->message();
        $this->fixture->takeAsDeliveryAndStop($message, '7');

        $this->endHoldsOf(new ReflectionClass(ReviewWithReviewer::class)->newInstanceWithoutConstructor(), '7');

        $this->expectException(ReviewerStillHeld::class);
        $this->fixture->deliver($message, new VerdictPerRole());
    }

    public function testAQueueOnAnotherConnectionThanTheHoldsIsRefusedAndEndsNoHold(): void
    {
        $this->fixture->start(1);
        $message = $this->message();
        $this->fixture->takeAsDeliveryAndStop($message, '7');

        try {
            $this->holds()->endHoldsOf($message, '7', DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
            self::fail('A queue on another connection was expected to be refused.');
        } catch (HoldNotOnTheQueue) {
        }

        $this->fixture->entities->clear();
        $this->expectException(ReviewerStillHeld::class);
        $this->fixture->deliver($message, new VerdictPerRole());
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
    }

    private function message(): ReviewWithReviewer
    {
        $message = $this->fixture->bus->messages[0];
        self::assertInstanceOf(ReviewWithReviewer::class, $message);

        return $message;
    }

    // On the entity manager's connection and inside a transaction, because the recovery runs it on that same connection inside the transaction that gives the delivery back.
    private function endHoldsOf(object $message, string $deliveryId): void
    {
        $connection = $this->fixture->entities->getConnection();
        $connection->transactional(fn () => $this->holds()->endHoldsOf($message, $deliveryId, $connection));
        $this->fixture->entities->clear();
    }

    // Only these two columns, because an earlier-release consumer writes a new start and conversation and nothing of the columns it does not know.
    private function startAsAnEarlierRelease(string $startedAt): void
    {
        $this->fixture->entities->getConnection()->executeStatement('UPDATE round_reviewer SET started_at = ?, conversation_id = ?', [$startedAt, new UuidV7()], [Types::STRING, UuidType::NAME]);
    }

    private function storedStart(): string
    {
        $startedAt = $this->fixture->entities->getConnection()->fetchOne('SELECT started_at FROM round_reviewer');
        self::assertIsString($startedAt);

        return $startedAt;
    }

    private function holds(): AbandonedReviewerHolds
    {
        return new AbandonedReviewerHolds($this->fixture->entities, $this->fixture->clock);
    }
}
