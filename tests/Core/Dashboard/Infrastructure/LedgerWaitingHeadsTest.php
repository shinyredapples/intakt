<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Dashboard\Infrastructure\LedgerWaitingHeads;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(LedgerWaitingHeads::class)]
final class LedgerWaitingHeadsTest extends TestCase
{
    public function testAnUnbrokenRunOfWaitsForTheSameHeadStartsAtItsFirstLine(): void
    {
        $rows = new LedgerWaitingHeads()->notFetchedIn(new RecordedEvents([
            $this->waiting('a', new DateTimeImmutable('2026-11-04T09:00:00Z')),
            $this->waiting('a', new DateTimeImmutable('2026-11-04T09:01:00Z')),
        ]));

        self::assertCount(1, $rows);
        self::assertEquals(new DateTimeImmutable('2026-11-04T09:00:00Z'), $rows[0]['waiting_since']);
    }

    public function testANewHeadOfThePullRequestStartsAWaitOfItsOwn(): void
    {
        $rows = new LedgerWaitingHeads()->notFetchedIn(new RecordedEvents([
            $this->waiting('a', new DateTimeImmutable('2026-11-04T09:00:00Z')),
            $this->waiting('b', new DateTimeImmutable('2026-11-04T12:00:00Z')),
        ]));

        self::assertCount(1, $rows);
        self::assertEquals(new DateTimeImmutable('2026-11-04T12:00:00Z'), $rows[0]['waiting_since']);
    }

    private function waiting(string $head, DateTimeImmutable $at): RecordedEvent
    {
        return new RecordedEvent(Uuid::v7(), new LedgerEvent(LedgerEventKind::HeadPending, json_encode([
            'project' => 'example',
            'change' => '7',
            'head' => str_repeat($head, 40),
            'cause' => 'head_not_fetched',
        ], JSON_THROW_ON_ERROR)), $at);
    }
}
