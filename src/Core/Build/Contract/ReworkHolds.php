<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

// The release side of the rework holds, for the watcher's tick, which reads main on every tick whether or not the listing changed.
interface ReworkHolds
{
    // Never throws, because a hold that stays one more tick is retried by the next one, and the tick's heads must not wait for it.
    public function releaseWhereMainMoved(string $project): void;
}
