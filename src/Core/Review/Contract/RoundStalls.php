<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

interface RoundStalls
{
    // True once the round is past the wait every door gives up on it at (its reviewers' review ceilings and the judge's), so a caller holding something for the round can let it go. False for a round still in time, for an id that carries no start time and for a round this install does not hold, because none of them has stalled.
    public function pastItsWaitCeiling(string $roundId): bool;
}
