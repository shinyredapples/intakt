<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\Contract;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\BuildRows;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(BuildRows::class)]
final class BuildRowsTest extends TestCase
{
    #[TestWith([LedgerEventKind::ReworkAccepted, '{"run":"1"}', true])]
    #[TestWith([LedgerEventKind::ReworkAccepted, '{"run":"1","blocker_merge":"c3"}', false])]
    #[TestWith([LedgerEventKind::ReworkRefused, '{"run":"1"}', false])]
    public function testOnlyAnAcceptedReworkThatMergesNoBlockerIsASendBack(LedgerEventKind $kind, string $payload, bool $sendBack): void
    {
        self::assertSame($sendBack, BuildRows::isSendBack($this->row($kind, $payload)));
    }

    #[TestWith(['{"step":"build_job","outcome":"asked","usage":null}', true])]
    #[TestWith(['{"step":"build_job","outcome":"asked"}', true])]
    #[TestWith(['{"step":"build_job","outcome":"asked","usage":{"reading":"not_reported"}}', false])]
    #[TestWith(['{"step":"build_job","outcome":"failed","usage":null}', false])]
    #[TestWith(['{"step":"task","outcome":"asked","usage":null}', false])]
    public function testOnlyAJobStepThatAskedWithoutAUsageWasParkedBeforeItsJob(string $payload, bool $parked): void
    {
        self::assertSame($parked, BuildRows::isParkedBeforeItsJob($this->row(LedgerEventKind::BuildStepEnded, $payload)));
    }

    private function row(LedgerEventKind $kind, string $payload): RecordedEvent
    {
        return new RecordedEvent(Uuid::v4(), new LedgerEvent($kind, $payload), new DateTimeImmutable('2026-12-16T10:00:00Z'));
    }
}
