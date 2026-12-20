<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// Apart from FailedJobs, because only the lane's one retry of a transient failure writes, and a read never needs the right to start a run: docs/design/05-architecture/08-merge.md.
interface FailedJobReruns
{
    // Sent once and never repeated by the forge, because a rerun answered with a failure may still have started, and a second one would cost the runner twice.
    /**
     * @throws ForgeWriteFailed
     * @throws ForgeRateLimited
     */
    public function rerunFailedJobsOf(string $project, FailedCiRun $run): void;
}
