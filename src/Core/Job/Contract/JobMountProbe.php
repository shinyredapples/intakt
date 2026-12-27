<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Contract;

// The engine looks for a bind mount's source on its own host, so this shows a folder missing there before a job fails on it (#4713).
interface JobMountProbe
{
    /**
     * @return list<JobMountProbeResult>
     *
     * @throws DockerEngineFailed
     */
    // One result per folder a job is handed, so a failed folder never hides the ones after it; DockerEngineFailed when the probes have no image to run in, because then no folder was looked at.
    public function probeEveryFolder(): array;
}
