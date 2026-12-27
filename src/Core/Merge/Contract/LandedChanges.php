<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Contract;

interface LandedChanges
{
    // Matched however the pull request address is spelled, because the forge and the review rounds spell it differently.
    /**
     * @return list<ChangeLanded>
     */
    public function of(string $project, string $change): array;
}
