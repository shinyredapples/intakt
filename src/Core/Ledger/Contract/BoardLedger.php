<?php

declare(strict_types=1);

namespace Intakt\Core\Ledger\Contract;

// Apart from Ledger, because only the board may leave out the build steps that no longer show a task.
interface BoardLedger
{
    // Every row in append order, in one read, except the build step rows that are not the one step showing their task; the board shown from it is the same as from readInOrder(), whatever the history of each task holds.
    public function readForBoard(): RecordedEvents;
}
