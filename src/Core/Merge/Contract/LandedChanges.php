<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Contract;

interface LandedChanges
{
    // A change the forge lists matches however its pull request address is spelled.
    /**
     * @return list<ChangeLanded>
     */
    public function of(string $project, string $change): array;
}
