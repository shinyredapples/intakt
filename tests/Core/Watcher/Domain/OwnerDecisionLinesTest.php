<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\Domain;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Watcher\Domain\OwnerDecisionLines;
use Intakt\Plugin\Forge\Contract\OwnerDecisionKind;
use Intakt\Plugin\Forge\Contract\OwnerHeadDecision;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(OwnerDecisionLines::class)]
#[UsesClass(OwnerHeadDecision::class)]
final class OwnerDecisionLinesTest extends TestCase
{
    // As a void of the head itself does, because the withdrawn approval no longer lifts the send-back before it.
    #[TestWith(['2026-12-20T11:59:59+00:00', OwnerDecisionKind::Approval])]
    #[TestWith(['2026-12-20T12:00:00+00:00', OwnerDecisionKind::Changes])]
    public function testAVoidOfAnotherHeadLetsTheSendBackBeforeTheApprovalStandAgain(string $until, OwnerDecisionKind $standing): void
    {
        $lines = new OwnerDecisionLines([
            $this->decided(LedgerEventKind::OwnerSentBackHead, '2026-12-20T11:00:00+00:00'),
            $this->decided(LedgerEventKind::OwnerApprovedHead, '2026-12-20T12:00:00+00:00'),
        ]);

        self::assertSame(OwnerDecisionKind::Approval, $lines->standing()?->kind);
        self::assertSame($standing, $lines->standing($this->at($until))?->kind);
    }

    private function decided(LedgerEventKind $kind, string $time): RecordedEvent
    {
        return new RecordedEvent(Uuid::v7(), new LedgerEvent($kind, json_encode(['head' => 'a', 'decided_at' => $time], JSON_THROW_ON_ERROR)), new DateTimeImmutable('2026-12-20T13:00:00+00:00'));
    }

    private function at(string $time): DateTimeImmutable
    {
        $moment = DateTimeImmutable::createFromFormat(DATE_ATOM, $time, new DateTimeZone('UTC'));
        self::assertInstanceOf(DateTimeImmutable::class, $moment);

        return $moment;
    }
}
