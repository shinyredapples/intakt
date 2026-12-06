<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Contract;

// Asked at an interval while the job runs, because only the caller knows what its job's output says about progress; the runner then signals the job's command, which decides how to wind down, so the job still ends and hands back its output.
interface JobWatcher
{
    // The output as the job has written it so far, which the job can still change.
    public function shouldWindDown(JobOutput $soFar): bool;

    // Asked instead when the runner refused the output so far, because the job writes it and must not skip a look by making it unreadable; it shows no progress and no tokens.
    public function shouldWindDownSeeingNothing(): bool;

    // Told only once the engine took the signal for a job still running, because a job that ended between the look and the signal was never wound down.
    public function signalled(): void;
}
