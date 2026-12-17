<?php

declare(strict_types=1);

namespace Intakt\Core\Ledger\Contract;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

// State another module keeps from the rows of one kind. On SQLite each row is applied inside the transaction that stores it, so the state never shows a row the database took back; on another engine that transaction only checks the state under its lock, because its snapshot may predate another writer's commit, and the next catch-up applies the row once it is committed. Caught up from the ledger for rows stored without it (before it existed, or straight into the table) once one of them is the newest of its kind, or, below that, once SQLite's trigger or an upgrade marked the state behind.
#[AutoconfigureTag]
interface LedgerProjection
{
    public function kind(): LedgerEventKind;

    // Each row once, in ledger position order, since the last forget(); the position orders the row among all rows of the ledger.
    public function apply(RecordedEvent $recorded, int $position): void;

    // Before the rows are applied again from the ledger's first one, because a row stored below the applied ones cannot be applied out of order.
    public function forget(): void;
}
