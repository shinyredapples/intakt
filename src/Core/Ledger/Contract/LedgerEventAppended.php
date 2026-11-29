<?php

declare(strict_types=1);

namespace Intakt\Core\Ledger\Contract;

// Dispatched only for a row the commit stored, so a listener never shows an event the database took back.
final readonly class LedgerEventAppended
{
    public function __construct(public RecordedEvent $recorded)
    {
    }
}
