<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Git\UseCase\PushBranch;

use Closure;
use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Ledger\Contract\Subjects;
use Intakt\Tests\Support\EventsReadAfter;
use LogicException;
use Override;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

// Reads back what it was given, in order, and can start to refuse, so a test can end a push at any phase boundary.
final class RecordingLedger implements Ledger
{
    public int $accepts = PHP_INT_MAX;

    /** @var array<string, Closure(): void> */
    private array $afterAppending = [];

    /** @var list<LedgerEvent> */
    private array $events = [];

    /** @param Closure(): void $do */
    public function afterAppending(LedgerEventKind $kind, Closure $do): void
    {
        $this->afterAppending[$kind->value] = $do;
    }

    #[Override]
    public function append(LedgerEvent $event): AppendResult
    {
        if (count($this->events) >= $this->accepts) {
            return AppendResult::failed('the ledger is down');
        }

        $this->events[] = $event;
        ($this->afterAppending[$event->kind->value] ?? static fn () => null)();

        return AppendResult::appended(Uuid::v7());
    }

    #[Override]
    public function readInOrder(): RecordedEvents
    {
        return $this->recorded($this->events);
    }

    #[Override]
    public function readOfKind(LedgerEventKind $kind): RecordedEvents
    {
        return $this->recorded(array_values(array_filter($this->events, static fn (LedgerEvent $event): bool => $event->kind === $kind)));
    }

    #[Override]
    public function readOfKindAbout(LedgerEventKind $kind, string $subject): RecordedEvents
    {
        return $this->recorded(array_values(array_filter($this->events, static fn (LedgerEvent $event): bool => $event->kind === $kind && $event->subject === $subject)));
    }

    #[Override]
    public function newestOfKindAbout(LedgerEventKind $kind, string $subject): ?RecordedEvent
    {
        return array_last([...$this->readOfKindAbout($kind, $subject)]);
    }

    #[Override]
    public function newestOfKind(LedgerEventKind $kind): ?RecordedEvent
    {
        return array_last(array_values(array_filter([...$this->readInOrder()], static fn (RecordedEvent $recorded): bool => $kind === $recorded->event->kind)));
    }

    #[Override]
    public function readOfKindWithoutSubject(LedgerEventKind $kind): RecordedEvents
    {
        return $this->recorded(array_values(array_filter($this->events, static fn (LedgerEvent $event): bool => $event->kind === $kind && null === $event->subject)));
    }

    #[Override]
    public function readOfKinds(LedgerEventKind ...$kinds): RecordedEvents
    {
        return $this->recorded(array_values(array_filter($this->events, static fn (LedgerEvent $event): bool => in_array($event->kind, $kinds, true))));
    }

    #[Override]
    public function readOfKindsFrom(Uuid $first, Subjects $subjects, LedgerEventKind ...$kinds): RecordedEvents
    {
        // Ids are made per read, so no id it was given can name one of its rows.
        return new RecordedEvents([]);
    }

    #[Override]
    public function readOfKindAfter(LedgerEventKind $kind, ?Uuid $after, int $limit): RecordedEvents
    {
        return new EventsReadAfter($this->readOfKind($kind))->read($after, $limit);
    }

    #[Override]
    public function readMentioning(Mentions $texts): RecordedEvents
    {
        return $this->recorded(array_values(array_filter($this->events, static fn (LedgerEvent $event): bool => array_any([...$texts], static fn (string $text): bool => str_contains($event->payload, $text)))));
    }

    #[Override]
    public function readOfKindsMentioning(Mentions $texts, LedgerEventKind ...$kinds): RecordedEvents
    {
        return $this->recorded(array_values(array_filter($this->events, static fn (LedgerEvent $event): bool => in_array($event->kind, $kinds, true) && array_any([...$texts], static fn (string $text): bool => str_contains($event->payload, $text)))));
    }

    /**
     * @return list<LedgerEventKind>
     */
    public function kinds(): array
    {
        return array_map(static fn (LedgerEvent $event): LedgerEventKind => $event->kind, $this->events);
    }

    /**
     * @return array<string, string>
     */
    public function payloadOf(LedgerEventKind $kind): array
    {
        return array_first($this->payloadsOf($kind)) ?? throw new LogicException('No such event was recorded.');
    }

    /**
     * @return list<array<string, string>>
     */
    public function payloadsOf(LedgerEventKind $kind): array
    {
        $payloads = [];

        foreach ($this->events as $event) {
            if ($event->kind === $kind) {
                /** @var array<string, string> $payload */
                $payload = json_decode($event->payload, true, flags: JSON_THROW_ON_ERROR);
                $payloads[] = $payload;
            }
        }

        return $payloads;
    }

    /**
     * @param list<LedgerEvent> $events
     */
    private function recorded(array $events): RecordedEvents
    {
        $moment = new MockClock('2026-11-25 10:00:00 UTC')->now();

        return new RecordedEvents(array_map(static fn (LedgerEvent $event): RecordedEvent => new RecordedEvent(Uuid::v7(), $event, $moment), $events));
    }
}
