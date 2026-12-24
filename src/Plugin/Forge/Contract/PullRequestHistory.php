<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// Apart from OpenChanges, because a report also needs the closed and merged pull requests, which no watch tick has time to read.
interface PullRequestHistory
{
    // Newest first, because a listing the forge cuts off then misses only the oldest pull requests.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function of(string $project): PastPullRequests;
}
