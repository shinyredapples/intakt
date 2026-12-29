<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// Apart from MainCheckDurations, because this costs the download of a whole job log and is asked only of a slow check about to be reported.
interface CheckTestReports
{
    // Slowest file first. Null when the check says nothing about its tests, because it can be stopped before they end.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function reportOf(string $project, MainCiRun $run): ?CheckTestReport;
}
