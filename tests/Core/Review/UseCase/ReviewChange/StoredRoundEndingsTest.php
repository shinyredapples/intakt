<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\ReviewChange;

use DateTimeImmutable;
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
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\UseCase\DecideRound\DecideRound;
use Intakt\Core\Review\UseCase\DecideRound\FailedVerdictSteps;
use Intakt\Core\Review\UseCase\ReviewChange\RoundEndReasons;
use Intakt\Core\Review\UseCase\ReviewChange\StoredRoundEndingLookup;
use Intakt\Core\Review\UseCase\ReviewChange\StoredRoundEndings;
use Intakt\Core\Review\UseCase\ReviewChange\UpperWait;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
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
final class StoredRoundEndingsTest extends TestCase
{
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
        return new StoredRoundEndings(new FailedVerdictSteps($transport, $ledger, new LedgerPayloads(StoredSerializerFactory::create())), new MockClock($now), new UpperWait())->lookup();
    }
}
