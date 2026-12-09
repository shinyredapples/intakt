<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

interface FailedCiFeedback
{
    // Only the jobs of this exact head count, because a red run of an older head says nothing about the work that is there now.
    /**
     * @throws ForgeReadFailed
     */
    public function of(string $project, CommitId $head): CiFeedback;
}
