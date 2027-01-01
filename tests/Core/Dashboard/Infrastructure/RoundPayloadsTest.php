<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Dashboard\Infrastructure\RoundPayloads;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Contract\PayloadDefaults;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\FindingIds;
use Intakt\Core\Review\Contract\ReviewerFindingsRecorded;
use Intakt\Core\Review\Infrastructure\StoredFindingIdsNormalizer;
use Intakt\Core\Review\Infrastructure\StoredJsonEncoder;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Uid\Uuid;

#[CoversClass(RoundPayloads::class)]
#[UsesClass(StoredSerializerFactory::class)]
#[UsesClass(LedgerPayloads::class)]
#[UsesClass(PayloadDefaults::class)]
#[UsesClass(ReviewerFindingsRecorded::class)]
#[UsesClass(FindingIds::class)]
#[UsesClass(StoredFindingIdsNormalizer::class)]
#[UsesClass(StoredJsonEncoder::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(RecordedEvent::class)]
final class RoundPayloadsTest extends TestCase
{
    public function testARepeatedStartReusesItsDecodingOnlyForTheSamePayloadAndTime(): void
    {
        $reader = $this->reader();
        $row = new RecordedEvent(Uuid::v7(), new LedgerEvent(
            LedgerEventKind::ReviewStarted,
            '{"round":"r1","project":"alpha","reviewers":2,"number":1}',
        ), new DateTimeImmutable('2026-11-01T12:00:00Z'));

        $first = $reader->startOf($row);
        self::assertNotNull($first);
        self::assertSame($first, $reader->startOf(clone $row));
        $later = new RecordedEvent($row->id, $row->event, $row->recordedAt->modify('+1 second'));
        self::assertSame($later->recordedAt, $reader->startOf($later)?->startedAt);
        $bad = new RecordedEvent($row->id, new LedgerEvent(LedgerEventKind::ReviewStarted, '{}'), $row->recordedAt);
        self::assertNull($reader->startOf($bad));
    }

    public function testARepeatedVerdictReusesItsMarksWithoutReusingThemForDifferentText(): void
    {
        $reader = $this->reader();
        $row = new RecordedEvent(Uuid::v7(), new LedgerEvent(
            LedgerEventKind::JudgeDone,
            '{"round":"r1","act":[],"follow_ups":[]}',
        ), new DateTimeImmutable('2026-11-01T12:00:00Z'));

        $first = $reader->verdictStepOf($row);
        self::assertNotNull($first);
        self::assertSame($first, $reader->verdictStepOf(clone $row));
        $bad = new RecordedEvent($row->id, new LedgerEvent(LedgerEventKind::JudgeDone, '{}'), $row->recordedAt);
        self::assertNull($reader->verdictStepOf($bad));
    }

    public function testFindingsAreReusedOnlyForIdenticalPayloads(): void
    {
        $reader = $this->reader();
        $row = new RecordedEvent(Uuid::v7(), new LedgerEvent(
            LedgerEventKind::JudgeDone,
            '{"findings":[{"id":"F1","severity":"P1","text":"first"}]}',
        ), new DateTimeImmutable('2026-11-01T12:00:00Z'));

        $first = $reader->checkedFindingsOf($row);
        self::assertNotNull($first);
        self::assertCount(1, $first);
        self::assertSame($first, $reader->checkedFindingsOf(clone $row));
        $changed = new RecordedEvent($row->id, new LedgerEvent(LedgerEventKind::JudgeDone, '{"findings":[]}'), $row->recordedAt);
        self::assertSame([], $reader->checkedFindingsOf($changed));
    }

    public function testPricingReusesDecodedCallsWithEndingsBeforeStarts(): void
    {
        $reader = $this->reader();
        $start = new RecordedEvent(Uuid::v7(), new LedgerEvent(LedgerEventKind::UsageRecorded, '{"call":"a","phase":"started","project":"p","tier":"standard"}'), new DateTimeImmutable('2026-11-01T12:00:00Z'));
        $end = new RecordedEvent(Uuid::v7(), new LedgerEvent(LedgerEventKind::UsageRecorded, '{"call":"a","phase":"settled","usages":[]}'), $start->recordedAt);
        $usage = $reader->usageIn([$end, $start]);

        self::assertNotNull($reader->usageOf($start));
        self::assertNotNull($reader->usageOf($end));
        self::assertSame([$reader->usageOf($start)], [...$usage->starts]);
        self::assertSame([$reader->usageOf($end)], [...$usage->endings]);
    }

    public function testBackgroundPricingDoesNotRetainCallsAcrossPages(): void
    {
        $requests = new RequestStack();
        $reader = new RoundPayloads(new LedgerPayloads(StoredSerializerFactory::create()), $requests);
        $row = new RecordedEvent(Uuid::v7(), new LedgerEvent(LedgerEventKind::UsageRecorded, '{"call":"a","phase":"started","project":"p","tier":"standard"}'), new DateTimeImmutable('2026-11-01T12:00:00Z'));

        $first = $reader->usageOf($row);
        self::assertNotNull($first);
        self::assertNotSame($first, $reader->usageOf($row));
        $requests->push(new Request());
        $cached = $reader->usageOf($row);
        self::assertSame($cached, $reader->usageOf($row));
        $requests->pop();
        self::assertNotSame($cached, $reader->usageOf($row));
    }

    public function testAnUnknownSeverityKeepsTheReportersFindingIdsAndLeavesTheSeveritiesOut(): void
    {
        $reader = $this->reader();
        $row = new RecordedEvent(Uuid::v7(), new LedgerEvent(
            LedgerEventKind::ReviewerFindingsRecorded,
            '{"round":"r1","reviewer":"r2","findings":["F1"],"severities":{"F1":"P9"}}',
        ), new DateTimeImmutable('2026-11-01T12:00:00Z'));

        $report = $reader->reviewerFindingsOf($row);
        self::assertSame($report, $reader->reviewerFindingsOf(clone $row));

        self::assertNotNull($report);
        self::assertSame(['F1'], [...$report->findings]);
        self::assertNull($report->severities);
    }

    private function reader(): RoundPayloads
    {
        $requests = new RequestStack();
        $requests->push(new Request());

        return new RoundPayloads(new LedgerPayloads(StoredSerializerFactory::create()), $requests);
    }
}
