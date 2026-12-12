<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

interface RunningBuilds
{
    // Without waiting, because a held run lock is the answer (that build runs); the locks it takes stay held until release(), so a worker that starts one of those builds meanwhile finds its lock held and comes back later.
    /**
     * @param list<BuildClaimedTask> $claims
     */
    public function closeIdle(array $claims): ClosedBuildStarts;
}
