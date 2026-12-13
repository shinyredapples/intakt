<?php

declare(strict_types=1);

namespace Intakt\Core\Ledger\Contract;

// Apart from Ledger, because only the board may leave out the build steps that no longer show a task, and every other reader needs them.
interface BoardLedger
{
    // Every row in append order and in one read, except the build steps that do not show their task, because the board is the same from it as from readInOrder(), whatever the history of each task holds; while a step stored without the kept rows (by a release before them) is not yet taken in, every step.
    public function readForBoard(): RecordedEvents;
}
