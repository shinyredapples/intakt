<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

interface OpenPullRequestCounts
{
    // The project's limit as configured now, with the newest count a fill recorded, so a page shows it without a forge read.
    public function of(string $project): OpenPullRequests;
}
