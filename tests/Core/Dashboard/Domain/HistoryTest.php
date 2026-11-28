<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Domain;

use DateTimeImmutable;
use Intakt\Core\Dashboard\Domain\History;
use Intakt\Core\Dashboard\Domain\HistoryRow;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(History::class)]
#[UsesClass(HistoryRow::class)]
#[UsesClass(PayloadFields::class)]
final class HistoryTest extends TestCase
{
    public function testEventsRecordedInTheSameSecondKeepAStableNewestFirstOrder(): void
    {
        $history = History::of(new RecordedEvents([
            $this->recorded('first', $this->noon()),
            $this->recorded('second', $this->noon()),
            $this->recorded('third', $this->noon()),
            $this->recorded('oldest', new DateTimeImmutable('2026-10-28T11:00:00+00:00')),
        ]));

        self::assertSame(['third', 'second', 'first', 'oldest'], array_map(static fn (HistoryRow $row): string => $row->who, $history->rows));
    }

    public function testEventsOfOneSecondAreOrderedByTheirIdsSoAPushedRowCanFindTheSamePlace(): void
    {
        $history = History::of(new RecordedEvents([
            $this->recordedWithId('stored first', '01a22206-ca00-7002-9ba7-bee5bfe2f767', new DateTimeImmutable('2026-11-28T12:00:00+00:00')),
            $this->recordedWithId('stored second', '01a22206-ca00-7002-9ba7-bee5bfd240e0', new DateTimeImmutable('2026-11-28T12:00:00+00:00')),
        ]));

        self::assertSame(['stored first', 'stored second'], array_map(static fn (HistoryRow $row): string => $row->who, $history->rows));
    }

    public function testARowsOrderPutsItsSecondBeforeItsIdSoTimeDecidesFirst(): void
    {
        $older = HistoryRow::of($this->recordedWithId('older', 'ffffffff-ffff-7fff-bfff-ffffffffffff', new DateTimeImmutable('2026-11-28T11:59:59+00:00')));
        $newer = HistoryRow::of($this->recordedWithId('newer', '00000000-0000-7000-8000-000000000000', new DateTimeImmutable('2026-11-28T13:00:00+01:00')));

        self::assertSame('20261128120000-00000000-0000-7000-8000-000000000000', $newer->order());
        self::assertGreaterThan(0, strcmp($newer->order(), $older->order()));
    }

    public function testAnEventNamingOnlyItsRoundBelongsToTheProjectTheRoundStartNames(): void
    {
        $round = Uuid::v7()->toRfc4122();

        $history = History::of(new RecordedEvents([
            $this->event(LedgerEventKind::ReviewStarted, ['round' => $round, 'project' => 'alpha'], $this->noon()),
            $this->event(LedgerEventKind::ReviewerStarted, ['round' => $round, 'role' => 'correctness'], $this->noon()),
            $this->event(LedgerEventKind::ReviewerStarted, ['round' => Uuid::v7()->toRfc4122()], $this->noon()),
        ]));

        self::assertSame([null, 'alpha', 'alpha'], array_map(static fn (HistoryRow $row): ?string => $row->project, $history->rows));
    }

    public function testAnEventThatNamesAnEmptyProjectStaysWithoutAProjectWhenItsRoundStartNamesOne(): void
    {
        $round = Uuid::v7()->toRfc4122();

        $history = History::of(new RecordedEvents([
            $this->event(LedgerEventKind::ReviewStarted, ['round' => $round, 'project' => 'alpha'], $this->noon()),
            $this->event(LedgerEventKind::OwnerAsked, ['round' => $round, 'project' => ''], $this->noon()),
            $this->event(LedgerEventKind::OwnerAsked, ['round' => $round, 'project' => '  '], $this->noon()),
        ]));

        self::assertSame([null, null, 'alpha'], array_map(static fn (HistoryRow $row): ?string => $row->project, $history->rows));
    }

    public function testTheProjectsOfAHistoryAreThoseItsRowsNameEachOnceAfterTheRoundJoin(): void
    {
        $round = Uuid::v7()->toRfc4122();

        $history = History::of(new RecordedEvents([
            $this->event(LedgerEventKind::ReviewerStarted, ['round' => $round], $this->noon()),
            $this->event(LedgerEventKind::ReviewStarted, ['round' => $round, 'project' => 'alpha'], $this->noon()),
            $this->event(LedgerEventKind::MainBootFailed, ['project' => 'beta'], $this->noon()),
            $this->event(LedgerEventKind::OwnerAsked, ['project' => ''], $this->noon()),
            $this->event(LedgerEventKind::OwnerAsked, ['actor' => 'owner'], $this->noon()),
        ]));

        self::assertEqualsCanonicalizing(['alpha', 'beta'], $history->projects());
    }

    public function testTheRowOfOneEventTakesItsRoundsProjectFromTheEventsOfThatRound(): void
    {
        $round = Uuid::v7()->toRfc4122();
        $reviewer = $this->event(LedgerEventKind::ReviewerStarted, ['round' => $round], $this->noon());

        $row = History::rowOf($reviewer, new RecordedEvents([
            $this->event(LedgerEventKind::ReviewStarted, ['round' => $round, 'project' => 'alpha'], $this->noon()),
            $reviewer,
        ]));

        self::assertSame('alpha', $row->project);
        self::assertSame($reviewer->id->toRfc4122(), $row->id);
    }

    public function testTheRowOfOneEventWithoutItsRoundsEventsKeepsNoProject(): void
    {
        $row = History::rowOf($this->event(LedgerEventKind::ReviewerStarted, ['round' => Uuid::v7()->toRfc4122()], $this->noon()), new RecordedEvents([]));

        self::assertNull($row->project);
    }

    private function noon(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-10-28T12:00:00+00:00');
    }

    private function recorded(string $who, DateTimeImmutable $at): RecordedEvent
    {
        return $this->event(LedgerEventKind::OwnerAsked, ['actor' => $who], $at);
    }

    private function recordedWithId(string $who, string $id, DateTimeImmutable $at): RecordedEvent
    {
        return new RecordedEvent(Uuid::fromString($id), new LedgerEvent(LedgerEventKind::OwnerAsked, json_encode(['actor' => $who], JSON_THROW_ON_ERROR)), $at);
    }

    /**
     * @param array<string, string> $payload
     */
    private function event(LedgerEventKind $kind, array $payload, DateTimeImmutable $at): RecordedEvent
    {
        return new RecordedEvent(Uuid::v7(), new LedgerEvent($kind, json_encode($payload, JSON_THROW_ON_ERROR)), $at);
    }
}
