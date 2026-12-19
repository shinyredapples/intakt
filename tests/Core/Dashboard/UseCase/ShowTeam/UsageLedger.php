<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase\ShowTeam;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\Budget\Infrastructure\ConfiguredPrices;
use Intakt\Core\Dashboard\UseCase\ShowTeam\LedgerAccountSpend;
use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Ledger\Contract\Subjects;
use Intakt\Tests\Support\EventsReadAfter;
use Intakt\Tests\Support\StoredSerializerFactory;
use InvalidArgumentException;
use Override;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

// Holds usage rows with the moment each was recorded, because the spend of a day or a week is read by that moment.
final class UsageLedger implements Ledger
{
    /** @var list<RecordedEvent> */
    private array $rows = [];

    public static function spendOf(self $ledger, ClockInterface $clock): LedgerAccountSpend
    {
        return new LedgerAccountSpend($ledger, new LedgerPayloads(StoredSerializerFactory::create()), new ConfiguredPrices(['big' => ['input' => 3.0, 'output' => 15.0, 'cache_read' => 0.3, 'cache_write' => 3.75]], '2026-11-01'), $clock);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function recordedAt(string $moment, array $payload): self
    {
        $at = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $moment, new DateTimeZone('UTC'));

        if (false === $at) {
            throw new InvalidArgumentException('Not a UTC moment: '.$moment);
        }

        $this->rows[] = new RecordedEvent(Uuid::v7(), new LedgerEvent(LedgerEventKind::UsageRecorded, json_encode($payload, JSON_THROW_ON_ERROR)), $at);

        return $this;
    }

    #[Override]
    public function append(LedgerEvent $event): AppendResult
    {
        return AppendResult::failed('read only');
    }

    #[Override]
    public function readInOrder(): RecordedEvents
    {
        return new RecordedEvents($this->rows);
    }

    #[Override]
    public function readOfKind(LedgerEventKind $kind): RecordedEvents
    {
        return new RecordedEvents(LedgerEventKind::UsageRecorded === $kind ? $this->rows : []);
    }

    #[Override]
    public function readOfKindAbout(LedgerEventKind $kind, string $subject): RecordedEvents
    {
        return new RecordedEvents([]);
    }

    #[Override]
    public function newestOfKindAbout(LedgerEventKind $kind, string $subject): ?RecordedEvent
    {
        return null;
    }

    #[Override]
    public function newestOfKind(LedgerEventKind $kind): ?RecordedEvent
    {
        return null;
    }

    #[Override]
    public function readOfKindWithoutSubject(LedgerEventKind $kind): RecordedEvents
    {
        return new RecordedEvents([]);
    }

    #[Override]
    public function readOfKinds(LedgerEventKind ...$kinds): RecordedEvents
    {
        return new RecordedEvents(in_array(LedgerEventKind::UsageRecorded, $kinds, true) ? $this->rows : []);
    }

    #[Override]
    public function readOfKindsFrom(Uuid $first, Subjects $subjects, LedgerEventKind ...$kinds): RecordedEvents
    {
        $at = array_find_key($this->rows, static fn (RecordedEvent $row): bool => $row->id->equals($first));

        return new RecordedEvents(null !== $at && in_array(LedgerEventKind::UsageRecorded, $kinds, true) ? array_slice($this->rows, $at) : []);
    }

    #[Override]
    public function readOfKindAfter(LedgerEventKind $kind, ?Uuid $after, int $limit): RecordedEvents
    {
        return new EventsReadAfter($this->readOfKind($kind))->read($after, $limit);
    }

    #[Override]
    public function readMentioning(Mentions $texts): RecordedEvents
    {
        return new RecordedEvents([]);
    }

    #[Override]
    public function readOfKindsMentioning(Mentions $texts, LedgerEventKind ...$kinds): RecordedEvents
    {
        return new RecordedEvents([]);
    }
}
