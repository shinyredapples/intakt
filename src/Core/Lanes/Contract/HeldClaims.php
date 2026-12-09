<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

use DateTimeImmutable;

interface HeldClaims
{
    // Held, as the update time of the issue revision it vouched for, only while the slot holds this exact claim and the work source still lists the task by the rule it picks by; the build refuses any other revision. A task no longer eligible keeps its slot for now (#4689).
    public function standingOf(SlotClaim $claim): ClaimStanding|DateTimeImmutable;
}
