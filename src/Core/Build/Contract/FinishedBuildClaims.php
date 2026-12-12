<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

interface FinishedBuildClaims
{
    // Asked per claim, not per task, because a later claim of the same task in the same slot has a build of its own that may still run.
    public function finished(BuildClaimedTask $claimed): bool;
}
