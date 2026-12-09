<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

interface HeldClaims
{
    // Released here when the work source no longer lists the task, because only the lane may give a slot back, and the parked task then shows why.
    public function standingOf(SlotClaim $claim): ClaimStanding;
}
