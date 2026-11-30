<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Contract;

use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;

interface MilestoneReads
{
    // Every open milestone with every open item in it, or a failure, because a milestone left out would never show as overdue.
    /**
     * @return list<OpenMilestone>
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function openOf(string $project): array;
}
