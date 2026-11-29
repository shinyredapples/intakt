<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Contract;

// Asked at an interval while the job runs, because only the caller knows what its job's output says about progress; the runner then signals the job's command, which decides how to wind down, so the job still ends and hands back its output.
interface JobWatcher
{
    // The output as the job has written it so far, which the job can still change.
    public function shouldWindDown(JobOutput $soFar): bool;
}
