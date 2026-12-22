<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\SymfonyAiVendor;

use DateTimeImmutable;
use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Ledger\Contract\Subjects;
use Override;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

final class InMemoryLedger implements Ledger
{
    /** @var list<LedgerEvent> */
    private array $events = [];
    /** @var array<int, DateTimeImmutable> */
    private array $moments = [];

    private int $appends = 0;

    // With a clock, each line is recorded at its moment, so a test can force the order of lines; without one all lines share a moment.
    /**
     * @param list<int> $lockedOut the appends another writer's lock refuses, counted from 1
     */
    public function __construct(private readonly int $accepted = PHP_INT_MAX, private readonly ?ClockInterface $clock = null, private readonly array $lockedOut = [])
    {
    }

    #[Override]
    public function append(LedgerEvent $event): AppendResult
    {
        if (in_array(++$this->appends, $this->lockedOut, true)) {
            return AppendResult::lockedOut('the event was not stored: a lock');
        }

        if (count($this->events) >= $this->accepted) {
            return AppendResult::failed('the ledger is down');
        }

        $this->events[] = $event;
        $this->moments[array_key_last($this->events)] = $this->clock?->now() ?? new DateTimeImmutable('2026-11-28T12:00:00Z');

        return AppendResult::appended(Uuid::v7());
    }

    #[Override]
    public function readInOrder(): RecordedEvents
    {
        return new RecordedEvents([]);
    }

    #[Override]
    public function readOfKind(LedgerEventKind $kind): RecordedEvents
    {
        return new RecordedEvents([]);
    }

    #[Override]
    public function readOfKindAbout(LedgerEventKind $kind, string $subject): RecordedEvents
    {
        $about = array_filter($this->events, static fn (LedgerEvent $event): bool => $kind === $event->kind && $subject === $event->subject);

        // Ids fixed by the position, because a caller keeps the id of a line and compares it with a later read of the same line.
        return new RecordedEvents(array_map(fn (LedgerEvent $event, int $position): RecordedEvent => new RecordedEvent(Uuid::v5(Uuid::fromString(Uuid::NAMESPACE_OID), (string) $position), $event, $this->moments[$position]), $about, array_keys($about)));
    }

    #[Override]
    public function newestOfKindAbout(LedgerEventKind $kind, string $subject): ?RecordedEvent
    {
        return array_last([...$this->readOfKindAbout($kind, $subject)]);
    }

    #[Override]
    public function newestOfKind(LedgerEventKind $kind): ?RecordedEvent
    {
        $position = array_key_last(array_filter($this->events, static fn (LedgerEvent $event): bool => $kind === $event->kind));

        // An id fixed by the position, because a caller compares two reads of the same row.
        return null === $position ? null : new RecordedEvent(Uuid::v5(Uuid::fromString(Uuid::NAMESPACE_OID), (string) $position), $this->events[$position], new DateTimeImmutable('2026-11-28T12:00:00Z'));
    }

    #[Override]
    public function readOfKindWithoutSubject(LedgerEventKind $kind): RecordedEvents
    {
        return new RecordedEvents([]);
    }

    #[Override]
    public function readOfKinds(LedgerEventKind ...$kinds): RecordedEvents
    {
        return new RecordedEvents([]);
    }

    #[Override]
    public function readOfKindsFrom(Uuid $first, Subjects $subjects, LedgerEventKind ...$kinds): RecordedEvents
    {
        return new RecordedEvents([]);
    }

    #[Override]
    public function readOfKindAfter(LedgerEventKind $kind, ?Uuid $after, int $limit): RecordedEvents
    {
        return new RecordedEvents([]);
    }

    #[Override]
    public function readMentioning(Mentions $texts): RecordedEvents
    {
        return new RecordedEvents([]);
    }

    #[Override]
    public function readOfKindsMentioning(Mentions $texts, LedgerEventKind ...$kinds): RecordedEvents
    {
        $mentioning = array_filter($this->events, static fn (LedgerEvent $event): bool => in_array($event->kind, $kinds, true) && array_any([...$texts], static fn (string $text): bool => str_contains($event->payload, $text)));

        return new RecordedEvents(array_values(array_map(static fn (LedgerEvent $event): RecordedEvent => new RecordedEvent(Uuid::v7(), $event, new DateTimeImmutable('2026-11-28T12:00:00Z')), $mentioning)));
    }

    public function count(): int
    {
        return count($this->events);
    }

    /**
     * @return list<LedgerEventKind>
     */
    public function kinds(): array
    {
        return array_map(static fn (LedgerEvent $event): LedgerEventKind => $event->kind, $this->events);
    }

    /**
     * @return list<?string>
     */
    public function subjects(): array
    {
        return array_map(static fn (LedgerEvent $event): ?string => $event->subject, $this->events);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function payloads(): array
    {
        $payloads = [];
        foreach ($this->events as $event) {
            /** @var array<string, mixed> $payload */
            $payload = json_decode($event->payload, true, flags: JSON_THROW_ON_ERROR);
            $payloads[] = $payload;
        }

        return $payloads;
    }
}
