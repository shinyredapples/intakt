<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

// Asked beside the ledger's CI lines, because a read that fails, waits or never starts writes none, so only the watcher's own record tells that it still has to ask.
interface OwedReads
{
    // True while the watcher keeps this head to read again and has not read its CI green, however long ago that read was due.
    public function isOwedOn(ListedHead $head): bool;
}
