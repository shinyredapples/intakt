<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Contract;

use DateTimeImmutable;

// Asked at an interval while the job runs, because only the caller knows what its job's output says about progress; the runner then signals the job's command, which decides how to wind down, so the job still ends and hands back its output.
interface JobWatcher
{
    // The output as the job has written it so far, which the job can still change; null when the runner would refuse it, because the job must not escape a limit the watcher holds on figures of its own by spoiling its output.
    public function shouldWindDown(?JobOutput $soFar): bool;

    // Told only once the engine took the signal for a job still running, because a job that ended between the look and the signal was never wound down.
    public function signalled(): void;

    // When a limit of the watcher's own falls due, so the runner looks then and not up to an interval later, when the job may already have ended by itself; null when no look is due before the next interval.
    public function lookAgainBy(): ?DateTimeImmutable;
}
