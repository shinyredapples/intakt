<?php

declare(strict_types=1);

namespace Intakt\Core\Git\Contract;

use NoDiscard;

interface LandingPaths
{
    // Between the two commits the landing names and never today's main, because main moves on right after a landing and would list what others changed.
    /**
     * @throws LandingPathsNotRead
     */
    #[NoDiscard]
    public function of(BranchMerge $landing): Paths;
}
