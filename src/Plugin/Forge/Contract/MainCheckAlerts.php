<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// One open issue per project, which each later slow run on main or on a pull request updates, so a slow check is one thing to fix and not one issue per run.
interface MainCheckAlerts
{
    // Returns the number of the issue filed or updated, and takes the one the last publication returned (null for none). A lookup that fails files nothing, because a missed standing issue would be filed a second time.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeWriteFailed
     * @throws ForgeRateLimited
     */
    public function publish(string $project, MainCheckAlert $alert, ?int $recorded): int;
}
