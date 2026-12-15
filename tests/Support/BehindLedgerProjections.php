<?php

declare(strict_types=1);

namespace Intakt\Tests\Support;

use Intakt\Core\Ledger\Contract\LedgerProjection;
use Intakt\Core\Ledger\Contract\LedgerProjections;

// For a ledger kept in memory, which stores no row a projection could keep: every state is behind, so its readers take the rows from that ledger, as they do when a step commits after their catch-up.
final readonly class BehindLedgerProjections implements LedgerProjections
{
    public function catchUp(LedgerProjection $projection): void
    {
    }

    public function isCaughtUp(LedgerProjection $projection): bool
    {
        return false;
    }
}
