<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

interface HeldClaims
{
    // Held only while the slot holds this exact claim and the work source still lists the task by the rule it picks by. A task no longer eligible keeps its slot for now (#4689).
    public function standingOf(SlotClaim $claim): ClaimStanding;
}
