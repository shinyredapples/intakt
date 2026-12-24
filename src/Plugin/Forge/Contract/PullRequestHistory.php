<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// Apart from OpenChanges, because a report also needs the closed and merged pull requests, which no watch tick has time to read.
interface PullRequestHistory
{
    // Newest first, open, closed and merged alike.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function of(string $project): PastPullRequests;
}
