<?php

declare(strict_types=1);

namespace Intakt\Tests\Support;

use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Symfony\Component\Uid\Uuid;

// One home for the in-memory ledgers' Ledger::readOfKindAfter(), so every test ledger pages as DoctrineLedger does: after the named event, or from the first, at most the limit, and nothing after an id it does not hold.
final readonly class EventsReadAfter
{
    public function __construct(private RecordedEvents $ofKind)
    {
    }

    public function read(?Uuid $after, int $limit): RecordedEvents
    {
        $rows = iterator_to_array($this->ofKind, false);
        $from = null === $after ? 0 : array_find_key($rows, static fn (RecordedEvent $row): bool => $row->id->equals($after));

        return new RecordedEvents(null === $from ? [] : array_slice($rows, null === $after ? 0 : $from + 1, $limit));
    }
}
