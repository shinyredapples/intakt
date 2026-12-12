<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

// The watcher's last stored listing of a project, so a reader can leave a closed or merged pull request out of what still waits.
interface PullRequestListings
{
    public function of(string $project): ListedOpenPullRequests;
}
