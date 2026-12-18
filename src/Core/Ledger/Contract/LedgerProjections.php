<?php

declare(strict_types=1);

namespace Intakt\Core\Ledger\Contract;

interface LedgerProjections
{
    // Applies the rows of the projection's kind it has not seen yet; a read that finds it caught up writes nothing, so a reader calls it before each read.
    public function catchUp(LedgerProjection $projection): void;

    // Writes nothing, so a reader can ask inside the transaction it reads the projection's state in: true when that state holds every row of its kind the transaction sees.
    public function isCaughtUp(LedgerProjection $projection): bool;
}
