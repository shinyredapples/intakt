<?php

declare(strict_types=1);

namespace Intakt\Tests\Support;

use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Ledger\Contract\Subjects;
use Symfony\Component\Uid\Uuid;

// One home for the in-memory ledgers' Ledger::readOfKindsFrom(), so every test ledger selects as DoctrineLedger does: from the named event on, of the kinds, about an asked subject or about none.
final readonly class EventsReadFrom
{
    /**
     * @param list<RecordedEvent> $recorded
     */
    public function __construct(private array $recorded)
    {
    }

    public function read(Uuid $first, Subjects $subjects, LedgerEventKind ...$kinds): RecordedEvents
    {
        $at = array_find_key($this->recorded, static fn (RecordedEvent $recorded): bool => $recorded->id->equals($first));

        // Nothing for an unknown id, because the database's position subquery then compares with null.
        if (null === $at) {
            return new RecordedEvents([]);
        }

        $about = [...$subjects];

        return new RecordedEvents(array_values(array_filter(
            array_slice($this->recorded, $at),
            static fn (RecordedEvent $recorded): bool => in_array($recorded->event->kind, $kinds, true) && (null === $recorded->event->subject || in_array($recorded->event->subject, $about, true)),
        )));
    }
}
