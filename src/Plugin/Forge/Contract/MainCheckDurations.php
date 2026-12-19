<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// Two reads, because the watcher lists main's runs on every tick but reads the check job only of an attempt it has not recorded yet.
interface MainCheckDurations
{
    // Newest first, one page only, because only main's recent runs are measured; none for a project that lives on no forge with CI.
    /**
     * @return list<MainCiRun>
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function completedRunsOn(string $project, string $branch): array;

    // Null when the attempt ran no check job, because main can reuse a pull request's result and a zero would read as a fast check.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function checkOf(string $project, MainCiRun $run): ?MainCheckDuration;
}
