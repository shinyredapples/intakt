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
use Intakt\Core\Review\Contract\FindingIds;
use Intakt\Core\Review\Contract\ReviewStarted;
use Intakt\Core\Review\Contract\RoundEnding;
use Intakt\Core\Review\Contract\RoundEndingLookup;
use Intakt\Core\Review\Contract\RoundEndings;
use Intakt\Core\Review\Contract\RoundEnds;
use Intakt\Core\Review\Contract\VerdictStepDone;
use Intakt\Core\Review\UseCase\ReviewChange\LedgerRoundsInProgress;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Uid\Uuid;

#[CoversClass(LedgerRoundsInProgress::class)]
#[UsesClass(LedgerPayloads::class)]
#[UsesClass(ReviewStarted::class)]
#[UsesClass(VerdictStepDone::class)]
#[UsesClass(RoundEnding::class)]
final class LedgerRoundsInProgressTest extends KernelTestCase
{
    /** @var list<RecordedEvent> */
    private array $recorded = [];

    public function testAStartedRoundThatMayStillBeJudgedIsInProgress(): void
    {
        $this->start('round-1');

        self::assertSame(1, $this->inProgress([])->count());
    }

    public function testAJudgedRoundIsNoLongerInProgress(): void
    {
        $this->start('round-1');
        $this->start('round-2');
        $this->judge('round-1');

        self::assertSame(1, $this->inProgress([])->count());
    }

    public function testARoundThatFailedOrPassedItsUpperWaitIsNoLongerInProgress(): void
    {
        $this->start('round-1');

        self::assertSame(0, $this->inProgress(['round-1'])->count());
    }

    private function start(string $round): void
    {
        $this->append(LedgerEventKind::ReviewStarted, new ReviewStarted($round, 'alpha', 2, 'feature', 1, 'A task.'));
    }

    /**
     * @param list<string> $ended
     */
    private function inProgress(array $ended): LedgerRoundsInProgress
    {
        $lookup = self::createStub(RoundEndingLookup::class);
        $lookup->method('ofUnjudged')->willReturnCallback(static fn (string $round): ?RoundEnding => in_array($round, $ended, true) ? new RoundEnding(RoundEnds::NoOutcomeInTime, 'no outcome in time') : null);
        $endings = self::createStub(RoundEndings::class);
        $endings->method('lookup')->willReturn($lookup);
        $payloads = self::getContainer()->get(LedgerPayloads::class);
        self::assertInstanceOf(LedgerPayloads::class, $payloads);

        $ledger = self::createStub(Ledger::class);
        $ledger->method('readOfKind')->willReturnCallback(fn (LedgerEventKind $kind): RecordedEvents => new RecordedEvents(array_values(array_filter($this->recorded, static fn (RecordedEvent $row): bool => $kind === $row->event->kind))));

        return new LedgerRoundsInProgress($ledger, $payloads, $endings);
    }

    private function judge(string $round): void
    {
        $this->append(LedgerEventKind::JudgeDone, new VerdictStepDone($round, new FindingIds(), new FindingIds(), []));
    }

    private function append(LedgerEventKind $kind, object $payload): void
    {
        $serializer = self::getContainer()->get('serializer.stored');
        self::assertInstanceOf(SerializerInterface::class, $serializer);
        $this->recorded[] = new RecordedEvent(Uuid::v7(), new LedgerEvent($kind, $serializer->serialize($payload, JsonEncoder::FORMAT)), new DateTimeImmutable('2026-12-12T08:00:00Z'));
    }
}
