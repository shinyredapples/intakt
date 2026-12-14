<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase\ReplayDemo;

use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

// Stamps each row with the clock's moment at its append, so a test reads when the replay wrote it without waiting.
final class ClockedLedger implements Ledger
{
    /** @var list<RecordedEvent> */
    private array $recorded = [];

    private ?int $failingAppend = null;

    private float $secondsPerAppend = 0.0;

    public function __construct(private readonly ClockInterface $clock)
    {
    }

    public function failAppend(int $number): void
    {
        $this->failingAppend = $number;
    }

    // Each append then moves the clock on, as a database write takes time the replay must not add to the recorded gaps.
    public function takeSecondsPerAppend(float $seconds): void
    {
        $this->secondsPerAppend = $seconds;
    }

    public function append(LedgerEvent $event): AppendResult
    {
        if (count($this->recorded) + 1 === $this->failingAppend) {
            return AppendResult::failed('disk full');
        }

        $id = Uuid::v7();
        $this->recorded[] = new RecordedEvent($id, $event, $this->clock->now());
        $this->clock->sleep($this->secondsPerAppend);

        return AppendResult::appended($id);
    }

    public function readInOrder(): RecordedEvents
    {
        return new RecordedEvents($this->recorded);
    }

    public function readOfKind(LedgerEventKind $kind): RecordedEvents
    {
        return new RecordedEvents(array_values(array_filter($this->recorded, static fn (RecordedEvent $recorded): bool => $kind === $recorded->event->kind)));
    }

    public function readOfKindAbout(LedgerEventKind $kind, string $subject): RecordedEvents
    {
        return new RecordedEvents(array_values(array_filter($this->recorded, static fn (RecordedEvent $recorded): bool => $kind === $recorded->event->kind && $subject === $recorded->event->subject)));
    }

    public function newestOfKindAbout(LedgerEventKind $kind, string $subject): ?RecordedEvent
    {
        return array_last([...$this->readOfKindAbout($kind, $subject)]);
    }

    public function newestOfKind(LedgerEventKind $kind): ?RecordedEvent
    {
        return array_last(array_values(array_filter($this->recorded, static fn (RecordedEvent $recorded): bool => $kind === $recorded->event->kind)));
    }

    public function readOfKindWithoutSubject(LedgerEventKind $kind): RecordedEvents
    {
        return new RecordedEvents(array_values(array_filter($this->recorded, static fn (RecordedEvent $recorded): bool => $kind === $recorded->event->kind && null === $recorded->event->subject)));
    }

    public function readOfKinds(LedgerEventKind ...$kinds): RecordedEvents
    {
        return new RecordedEvents(array_values(array_filter($this->recorded, static fn (RecordedEvent $recorded): bool => in_array($recorded->event->kind, $kinds, true))));
    }

    /**
     * @param list<string> $subjects
     */
    public function readOfKindsFrom(Uuid $first, array $subjects, LedgerEventKind ...$kinds): RecordedEvents
    {
        $at = array_find_key($this->recorded, static fn (RecordedEvent $recorded): bool => $recorded->id->equals($first));

        if (null === $at) {
            return new RecordedEvents([]);
        }

        return new RecordedEvents(array_values(array_filter(array_slice($this->recorded, $at), static fn (RecordedEvent $recorded): bool => in_array($recorded->event->kind, $kinds, true) && (null === $recorded->event->subject || in_array($recorded->event->subject, $subjects, true)))));
    }

    public function readMentioning(Mentions $texts): RecordedEvents
    {
        return new RecordedEvents(array_values(array_filter($this->recorded, static fn (RecordedEvent $recorded): bool => array_any([...$texts], static fn (string $text): bool => str_contains($recorded->event->payload, $text)))));
    }

    public function readOfKindsMentioning(Mentions $texts, LedgerEventKind ...$kinds): RecordedEvents
    {
        return new RecordedEvents(array_values(array_filter($this->recorded, static fn (RecordedEvent $recorded): bool => in_array($recorded->event->kind, $kinds, true) && array_any([...$texts], static fn (string $text): bool => str_contains($recorded->event->payload, $text)))));
    }
}
