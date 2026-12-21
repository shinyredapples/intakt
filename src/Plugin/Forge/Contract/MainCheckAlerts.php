<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// One open issue per project, which each later slow run updates, so a slow main is one thing to fix and not one issue per run.
interface MainCheckAlerts
{
    // The number of the issue filed or updated; a lookup that fails files nothing, because a missed standing issue would be filed a second time.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeWriteFailed
     * @throws ForgeRateLimited
     */
    public function publish(string $project, MainCheckAlert $alert): int;
}
