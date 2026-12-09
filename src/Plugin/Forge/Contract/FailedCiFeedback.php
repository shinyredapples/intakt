<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

interface FailedCiFeedback
{
    // Only the jobs of this exact head count, because a red run of an older head says nothing about the work that is there now; the change binds the runs to the pull request being reworked, because another one can run the same head against a base no scan read.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function of(string $project, ChangeId $change, CommitId $head): CiFeedback;
}
