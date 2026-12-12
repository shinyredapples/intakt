<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

// The pull requests the watcher's last listing of a project found open, so a reader can leave a closed or merged pull request out of what still waits.
interface ListedOpenPullRequests
{
    /**
     * @return list<string> the change addresses as the forge listed them
     */
    public function of(string $project): array;
}
