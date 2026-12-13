<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

// Apart from the heads' own reads, because main's CI can turn red while no head of the project changes.
interface MainCiBlockers
{
    // Never throws for a forge failure, because a missed mark is made on the next tick and must not stop the watch.
    public function markIn(string $project): void;
}
