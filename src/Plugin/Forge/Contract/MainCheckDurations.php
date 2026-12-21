<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// A listing and a job read apart, because a listing names attempts the watcher has already recorded and the check job is read only of an attempt it has not recorded yet.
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

    // Only the runs of the pull request's current head, because the status reports what the pull request runs now and an earlier head's runs no longer measure it; none for a project that lives on no forge with CI.
    /**
     * @return list<MainCiRun>
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws ChangeNotFound
     */
    public function completedRunsOfChange(string $project, OpenChange $change): array;

    // Null when the attempt ran no check job, because main can reuse a pull request's result and a zero would read as a fast check.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function checkOf(string $project, MainCiRun $run): ?MainCheckDuration;
}
