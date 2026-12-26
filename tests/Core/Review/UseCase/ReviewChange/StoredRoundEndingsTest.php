<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\ReviewChange;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Review\Contract\RoundEnding;
use Intakt\Core\Review\Contract\RoundEndingLookup;
use Intakt\Core\Review\Contract\RoundEnds;
use Intakt\Core\Review\Contract\VerdictStepFailed;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\UseCase\DecideRound\DecideRound;
use Intakt\Core\Review\UseCase\DecideRound\FailedVerdictSteps;
use Intakt\Core\Review\UseCase\ReviewChange\RoundEndReasons;
use Intakt\Core\Review\UseCase\ReviewChange\StoredRoundEndingLookup;
use Intakt\Core\Review\UseCase\ReviewChange\StoredRoundEndings;
use Intakt\Core\Review\UseCase\ReviewChange\UpperWait;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerPanels;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Uid\Uuid;

#[CoversClass(StoredRoundEndings::class)]
#[CoversClass(StoredRoundEndingLookup::class)]
#[UsesClass(RoundEnding::class)]
#[UsesClass(RoundEndReasons::class)]
#[UsesClass(UpperWait::class)]
#[UsesClass(FailedVerdictSteps::class)]
#[UsesClass(DecideRound::class)]
#[UsesClass(VerdictStepFailed::class)]
#[UsesClass(LedgerPayloads::class)]
#[UsesClass(ReviewerPanels::class)]
#[UsesClass(RoundReviewer::class)]
final class StoredRoundEndingsTest extends TestCase
{
    private const string STORED_ROUND = '0199f000-0000-7000-8000-000000000001';

    public function testARoundWithinItsUpperWaitHasNotEnded(): void
    {
        $endings = $this->endingsAt('2026-10-28T14:59:59+00:00');

        self::assertNull($endings->ofUnjudged('round-1', 2, new DateTimeImmutable('2026-10-28T12:00:00+00:00')));
    }

    public function testARoundPastItsUpperWaitEndedWithNoOutcomeInTime(): void
    {
        $ending = $this->endingsAt('2026-10-28T15:00:00+00:00')->ofUnjudged('round-1', 2, new DateTimeImmutable('2026-10-28T12:00:00+00:00'));

        self::assertInstanceOf(RoundEnding::class, $ending);
        self::assertSame(RoundEnds::NoOutcomeInTime, $ending->end);
        self::assertStringStartsWith(RoundEndReasons::NO_OUTCOME_IN_TIME.': the round did not end within '.(2 * RoundReviewer::REVIEW_CEILING_SECONDS + UpperWait::JUDGE_SECONDS).' seconds', $ending->reason);
    }

    public function testARoundWithNoOutcomeInTimeEndedWhenItsUpperWaitRanOut(): void
    {
        $ending = $this->endingsAt('2026-10-28T15:05:00+00:00')->ofUnjudged('round-1', 2, new DateTimeImmutable('2026-10-28T12:00:00+00:00'));

        self::assertEquals(new DateTimeImmutable('2026-10-28T15:00:00+00:00'), $ending?->endedAt);
    }

    public function testAJudgingFailureRecordedInTheLedgerEndedTheRoundWhenItWasRecorded(): void
    {
        $ending = $this->endingsAt('2026-10-28T12:30:00+00:00', recorded: ['round-1'])->ofUnjudged('round-1', 2, new DateTimeImmutable('2026-10-28T11:00:00+00:00'));

        self::assertEquals(new DateTimeImmutable('2026-10-28T12:00:00+00:00'), $ending?->endedAt);
    }

    public function testARoundWhoseJudgingFailureIsRecordedInTheLedgerEndedWithJudgingFailedEvenWithinItsWait(): void
    {
        $ending = $this->endingsAt('2026-10-28T12:00:00+00:00', recorded: ['round-1'])->ofUnjudged('round-1', 2, new DateTimeImmutable('2026-10-28T12:00:00+00:00'));

        self::assertInstanceOf(RoundEnding::class, $ending);
        self::assertSame(RoundEnds::JudgingFailed, $ending->end);
        self::assertSame(RoundEndReasons::JUDGING_FAILED, $ending->reason);
    }

    public function testAJudgingFailureRecordedForAnotherRoundDoesNotEndThisOne(): void
    {
        $endings = $this->endingsAt('2026-10-28T12:00:00+00:00', recorded: ['round-2']);

        self::assertNull($endings->ofUnjudged('round-1', 2, new DateTimeImmutable('2026-10-28T12:00:00+00:00')));
    }

    public function testAJudgingParkedInTheFailureTransportWithoutALedgerRecordEndedWithJudgingFailedEvenPastItsWait(): void
    {
        $ending = $this->endingsAt('2026-10-29T12:00:00+00:00', parked: [new Envelope(new DecideRound('round-1'))])->ofUnjudged('round-1', 2, new DateTimeImmutable('2026-10-28T12:00:00+00:00'));

        self::assertSame(RoundEnds::JudgingFailed, $ending?->end);
    }

    public function testAJudgingParkedWithoutALedgerRecordHasNoTimeItEnded(): void
    {
        $ending = $this->endingsAt('2026-10-28T12:00:00+00:00', parked: [new Envelope(new DecideRound('round-1'))])->ofUnjudged('round-1', 2, new DateTimeImmutable('2026-10-28T12:00:00+00:00'));

        self::assertInstanceOf(RoundEnding::class, $ending);
        self::assertNull($ending->endedAt);
    }

    public function testARoundWhoseJudgingFailureIsRecordedReadsTheLedgerOnce(): void
    {
        $ledger = $this->createMock(Ledger::class);
        $ledger->expects(self::once())->method('readOfKind')->with(LedgerEventKind::JudgingFailed)->willReturn($this->judgingFailuresOf(['round-1']));

        $ending = $this->endingsReading($ledger, '2026-10-28T12:00:00+00:00')->ofUnjudged('round-1', 2, new DateTimeImmutable('2026-10-28T12:00:00+00:00'));

        self::assertEquals(new DateTimeImmutable('2026-10-28T12:00:00+00:00'), $ending?->endedAt);
    }

    public function testARoundWhoseJudgingIsOnlyParkedReadsTheLedgerOnce(): void
    {
        $ledger = $this->createMock(Ledger::class);
        $ledger->expects(self::once())->method('readOfKind')->with(LedgerEventKind::JudgingFailed)->willReturn($this->judgingFailuresOf([]));

        $ending = $this->endingsReading($ledger, '2026-10-28T12:00:00+00:00', [new Envelope(new DecideRound('round-1'))])->ofUnjudged('round-1', 2, new DateTimeImmutable('2026-10-28T12:00:00+00:00'));

        self::assertInstanceOf(RoundEnding::class, $ending);
        self::assertSame(RoundEnds::JudgingFailed, $ending->end);
        self::assertNull($ending->endedAt);
    }

    public function testTheEndingsOfManyUnjudgedRoundsListTheFailureTransportAndTheLedgerOnce(): void
    {
        $transport = $this->createMock(ListableReceiverInterface::class);
        $transport->expects(self::once())->method('all')->willReturn([new Envelope(new DecideRound('round-3'))]);
        $ledger = $this->createMock(Ledger::class);
        $ledger->expects(self::once())->method('readOfKind')->with(LedgerEventKind::JudgingFailed)->willReturn($this->judgingFailuresOf(['round-2']));
        $lookup = $this->lookupOn($transport, $ledger, '2026-10-28T12:00:00+00:00');
        $startedAt = new DateTimeImmutable('2026-10-28T12:00:00+00:00');

        self::assertNull($lookup->ofUnjudged('round-1', 2, $startedAt));
        self::assertSame(RoundEnds::JudgingFailed, $lookup->ofUnjudged('round-2', 2, $startedAt)?->end);
        self::assertSame(RoundEnds::JudgingFailed, $lookup->ofUnjudged('round-3', 2, $startedAt)?->end);
    }

    public function testRoundsTheLedgerRecordsAsFailedEndWithoutListingTheFailureTransport(): void
    {
        $transport = $this->createMock(ListableReceiverInterface::class);
        $transport->expects(self::never())->method('all');
        $ledger = self::createStub(Ledger::class);
        $ledger->method('readOfKind')->willReturn($this->judgingFailuresOf(['round-1', 'round-2']));
        $lookup = $this->lookupOn($transport, $ledger, '2026-10-28T12:00:00+00:00');
        $startedAt = new DateTimeImmutable('2026-10-28T12:00:00+00:00');

        self::assertSame(RoundEnds::JudgingFailed, $lookup->ofUnjudged('round-1', 2, $startedAt)?->end);
        self::assertSame(RoundEnds::JudgingFailed, $lookup->ofUnjudged('round-2', 2, $startedAt)?->end);
    }

    public function testARoundWithAReviewerThatEndedWithItsReplacedHeadHasEndedWithinItsWait(): void
    {
        $ending = $this->endingsOver([$this->reviewerOf(ReviewerState::Verdict, null), $this->reviewerOf(ReviewerState::Blocked, RoundReviewer::HEAD_REPLACED)], '2026-10-28T12:00:01+00:00')->ofUnjudged(self::STORED_ROUND, 2, new DateTimeImmutable('2026-10-28T12:00:00+00:00'));

        self::assertInstanceOf(RoundEnding::class, $ending);
        self::assertSame([RoundEnds::HeadReplaced, RoundReviewer::HEAD_REPLACED, null], [$ending->end, $ending->reason, $ending->endedAt]);
    }

    public function testARoundPastItsUpperWaitStillNamesItsReplacedHead(): void
    {
        $ending = $this->endingsOver([$this->reviewerOf(ReviewerState::Blocked, RoundReviewer::HEAD_REPLACED)], '2026-10-29T12:00:00+00:00')->ofUnjudged(self::STORED_ROUND, 2, new DateTimeImmutable('2026-10-28T12:00:00+00:00'));

        self::assertSame(RoundEnds::HeadReplaced, $ending?->end);
    }

    #[DataProvider('reviewersThatDoNotEndTheirRound')]
    public function testAReviewerThatDidNotEndWithItsReplacedHeadLeavesItsRoundRunning(ReviewerState $state, ?string $failure): void
    {
        $lookup = $this->endingsOver([$this->reviewerOf($state, $failure)], '2026-10-28T12:00:01+00:00');

        self::assertNull($lookup->ofUnjudged(self::STORED_ROUND, 2, new DateTimeImmutable('2026-10-28T12:00:00+00:00')));
    }

    /**
     * @return iterable<string, array{ReviewerState, ?string}>
     */
    public static function reviewersThatDoNotEndTheirRound(): iterable
    {
        yield 'running' => [ReviewerState::Running, null];
        yield 'blocked for another reason' => [ReviewerState::Blocked, 'the worker stopped twice before the reviewer had a verdict'];
        yield 'failed' => [ReviewerState::Failed, 'timeout'];
    }

    public function testAReplacedHeadOfAnotherRoundDoesNotEndThisOne(): void
    {
        $lookup = $this->endingsOver([$this->reviewerOf(ReviewerState::Blocked, RoundReviewer::HEAD_REPLACED)], '2026-10-28T12:00:01+00:00');

        self::assertNull($lookup->ofUnjudged('0199f000-0000-7000-8000-000000000002', 2, new DateTimeImmutable('2026-10-28T12:00:00+00:00')));
    }

    public function testTheEndingsOfManyUnjudgedRoundsReadTheReplacedHeadsOnce(): void
    {
        $entities = $this->createMock(EntityManagerInterface::class);
        $entities->expects(self::once())->method('createQuery')->willReturn($this->queryAnswering([$this->reviewerOf(ReviewerState::Blocked, RoundReviewer::HEAD_REPLACED)]));
        $lookup = $this->lookupReading($this->noFailedJudgings(), new ReviewerPanels($entities), '2026-10-28T12:00:01+00:00');
        $startedAt = new DateTimeImmutable('2026-10-28T12:00:00+00:00');

        self::assertNull($lookup->ofUnjudged('round-1', 2, $startedAt));
        self::assertSame(RoundEnds::HeadReplaced, $lookup->ofUnjudged(self::STORED_ROUND, 2, $startedAt)?->end);
    }

    /**
     * @param list<string>   $recorded
     * @param list<Envelope> $parked
     */
    private function endingsAt(string $now, array $recorded = [], array $parked = []): RoundEndingLookup
    {
        $ledger = self::createStub(Ledger::class);
        $ledger->method('readOfKind')->willReturn($this->judgingFailuresOf($recorded));

        return $this->endingsReading($ledger, $now, $parked);
    }

    /**
     * @param list<string> $rounds
     */
    private function judgingFailuresOf(array $rounds): RecordedEvents
    {
        return new RecordedEvents(array_map(
            static fn (string $round): RecordedEvent => new RecordedEvent(Uuid::v7(), new LedgerEvent(LedgerEventKind::JudgingFailed, json_encode(['round' => $round], JSON_THROW_ON_ERROR)), new DateTimeImmutable('2026-10-28T12:00:00+00:00')),
            $rounds,
        ));
    }

    /**
     * @param list<Envelope> $parked
     */
    private function endingsReading(Ledger $ledger, string $now, array $parked = []): RoundEndingLookup
    {
        $transport = self::createStub(ListableReceiverInterface::class);
        $transport->method('all')->willReturn($parked);

        return $this->lookupOn($transport, $ledger, $now);
    }

    private function lookupOn(ListableReceiverInterface $transport, Ledger $ledger, string $now): RoundEndingLookup
    {
        return $this->lookupReading($this->failedJudgingsOn($transport, $ledger), $this->panelsHolding([]), $now);
    }

    /**
     * @return array{id: Uuid, state: ReviewerState, failure: ?string}
     */
    private function reviewerOf(ReviewerState $state, ?string $failure): array
    {
        return ['id' => Uuid::fromString(self::STORED_ROUND), 'state' => $state, 'failure' => $failure];
    }

    /**
     * @param list<array{id: Uuid, state: ReviewerState, failure: ?string}> $reviewers
     */
    private function endingsOver(array $reviewers, string $now): RoundEndingLookup
    {
        return $this->lookupReading($this->noFailedJudgings(), $this->panelsHolding($reviewers), $now);
    }

    /**
     * @param list<array{id: Uuid, state: ReviewerState, failure: ?string}> $reviewers
     */
    private function queryAnswering(array $reviewers): Query
    {
        $query = self::createStub(Query::class);
        $query->method('setParameter')->willReturnSelf();
        $query->method('getArrayResult')->willReturn($reviewers);

        return $query;
    }

    private function noFailedJudgings(): FailedVerdictSteps
    {
        $ledger = self::createStub(Ledger::class);
        $ledger->method('readOfKind')->willReturn($this->judgingFailuresOf([]));

        return $this->failedJudgingsOn(self::createStub(ListableReceiverInterface::class), $ledger);
    }

    private function failedJudgingsOn(ListableReceiverInterface $transport, Ledger $ledger): FailedVerdictSteps
    {
        return new FailedVerdictSteps($transport, $ledger, new LedgerPayloads(StoredSerializerFactory::create()));
    }

    /**
     * @param list<array{id: Uuid, state: ReviewerState, failure: ?string}> $reviewers
     */
    private function panelsHolding(array $reviewers): ReviewerPanels
    {
        $entities = self::createStub(EntityManagerInterface::class);
        $entities->method('createQuery')->willReturn($this->queryAnswering($reviewers));

        return new ReviewerPanels($entities);
    }

    private function lookupReading(FailedVerdictSteps $failedJudgings, ReviewerPanels $panels, string $now): RoundEndingLookup
    {
        return new StoredRoundEndings($failedJudgings, $panels, new MockClock($now), new UpperWait())->lookup();
    }
}
