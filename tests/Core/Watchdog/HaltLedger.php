<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watchdog;

use DateTimeImmutable;
use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Override;
use RuntimeException;
use Symfony\Component\Uid\Uuid;

final class HaltLedger implements Ledger
{
    /** @var list<RecordedEvent> */
    private array $recorded = [];

    private bool $refusing = false;

    private ?int $limit = null;

    private ?LedgerEventKind $unreadable = null;

    /** @var array<string, int> */
    private array $reads = [];

    #[Override]
    public function append(LedgerEvent $event): AppendResult
    {
        if ($this->refusing || (null !== $this->limit && count($this->recorded) >= $this->limit)) {
            return AppendResult::failed('the ledger is down');
        }

        $id = Uuid::v7();
        $this->recorded[] = new RecordedEvent($id, $event, new DateTimeImmutable('2026-11-21T09:00:00Z'));

        return AppendResult::appended($id);
    }

    #[Override]
    public function readInOrder(): RecordedEvents
    {
        return new RecordedEvents($this->recorded);
    }

    #[Override]
    public function readOfKind(LedgerEventKind $kind): RecordedEvents
    {
        $this->reads[$kind->value] = ($this->reads[$kind->value] ?? 0) + 1;
        if ($kind === $this->unreadable) {
            throw new RuntimeException('the ledger cannot be read');
        }

        return new RecordedEvents(array_values(array_filter($this->recorded, static fn (RecordedEvent $recorded): bool => $kind === $recorded->event->kind)));
    }

    #[Override]
    public function readOfKindAbout(LedgerEventKind $kind, string $subject): RecordedEvents
    {
        return new RecordedEvents(array_values(array_filter($this->recorded, static fn (RecordedEvent $recorded): bool => $kind === $recorded->event->kind && $subject === $recorded->event->subject)));
    }

    #[Override]
    public function newestOfKindAbout(LedgerEventKind $kind, string $subject): ?RecordedEvent
    {
        return array_last([...$this->readOfKindAbout($kind, $subject)]);
    }

    #[Override]
    public function newestOfKind(LedgerEventKind $kind): ?RecordedEvent
    {
        return array_last(array_values(array_filter($this->recorded, static fn (RecordedEvent $recorded): bool => $kind === $recorded->event->kind)));
    }

    #[Override]
    public function readOfKindWithoutSubject(LedgerEventKind $kind): RecordedEvents
    {
        return new RecordedEvents(array_values(array_filter($this->recorded, static fn (RecordedEvent $recorded): bool => $kind === $recorded->event->kind && null === $recorded->event->subject)));
    }

    #[Override]
    public function readOfKinds(LedgerEventKind ...$kinds): RecordedEvents
    {
        foreach ($kinds as $kind) {
            $this->reads[$kind->value] = ($this->reads[$kind->value] ?? 0) + 1;
        }

        if (in_array($this->unreadable, $kinds, true)) {
            throw new RuntimeException('the ledger cannot be read');
        }

        return new RecordedEvents(array_values(array_filter($this->recorded, static fn (RecordedEvent $recorded): bool => in_array($recorded->event->kind, $kinds, true))));
    }

    /**
     * @param list<string> $subjects
     */
    #[Override]
    public function readOfKindsFrom(Uuid $first, array $subjects, LedgerEventKind ...$kinds): RecordedEvents
    {
        foreach ($kinds as $kind) {
            $this->reads[$kind->value] = ($this->reads[$kind->value] ?? 0) + 1;
        }

        if (in_array($this->unreadable, $kinds, true)) {
            throw new RuntimeException('the ledger cannot be read');
        }

        $at = array_find_key($this->recorded, static fn (RecordedEvent $recorded): bool => $recorded->id->equals($first));

        if (null === $at) {
            return new RecordedEvents([]);
        }

        return new RecordedEvents(array_values(array_filter(array_slice($this->recorded, $at), static fn (RecordedEvent $recorded): bool => in_array($recorded->event->kind, $kinds, true) && (null === $recorded->event->subject || in_array($recorded->event->subject, $subjects, true)))));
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

    public function refuseAppends(): void
    {
        $this->refusing = true;
    }

    public function refuseAppendsBeyond(int $events): void
    {
        $this->limit = $events;
    }

    public function takeAppendsAgain(): void
    {
        $this->limit = null;
    }

    public function failReadsOf(LedgerEventKind $kind): void
    {
        $this->unreadable = $kind;
    }

    public function readAgain(): void
    {
        $this->unreadable = null;
    }

    public function readsOf(LedgerEventKind $kind): int
    {
        return $this->reads[$kind->value] ?? 0;
    }

    /**
     * @return list<LedgerEventKind>
     */
    public function kinds(): array
    {
        return array_map(static fn (RecordedEvent $recorded): LedgerEventKind => $recorded->event->kind, $this->recorded);
    }

    /**
     * @return list<string>
     */
    public function payloads(): array
    {
        return array_map(static fn (RecordedEvent $recorded): string => $recorded->event->payload, $this->recorded);
    }
}
