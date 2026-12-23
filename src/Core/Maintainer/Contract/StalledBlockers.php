<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Contract;

interface StalledBlockers
{
    // As the last timed check found them, so a blocker that merged or moved since stays until the next check, at most a minute.
    /**
     * @return list<StalledBlocker>
     */
    public function standingOldestFirst(): array;
}
