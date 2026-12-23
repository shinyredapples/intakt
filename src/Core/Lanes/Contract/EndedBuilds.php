<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

interface EndedBuilds
{
    // Queues the release of the claim's slot, so the slot is free once a worker handled it; a slot that no longer holds the task then keeps what it holds.
    public function release(SlotClaim $claim, BuildEnd $end): void;
}
