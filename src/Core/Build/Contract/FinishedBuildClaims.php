<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

interface FinishedBuildClaims
{
    // True once the build of exactly this claim ran to its end, passed or not; a later claim of the same task in the same slot has its own answer.
    public function finished(BuildClaimedTask $claimed): bool;
}
