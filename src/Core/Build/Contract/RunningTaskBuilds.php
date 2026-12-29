<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

// By task and not by claim, because a rework started from the console holds no claim of a build slot.
interface RunningTaskBuilds
{
    // True only while a build or a rework of the task works on this install, so a slot held for parked work answers false.
    public function isRunning(string $project, int $task): bool;
}
