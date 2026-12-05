<?php

declare(strict_types=1);

namespace Intakt\Core\Outage\Contract;

use NoDiscard;

// A yes or no and not the Reachability itself, because the start gate needs only whether to wait, and a later outage state can answer it without probing.
interface OutageStatus
{
    #[NoDiscard]
    public function isOffline(): bool;
}
