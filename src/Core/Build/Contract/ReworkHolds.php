<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

// Only the release side is a contract, because the watcher's tick must read main on every tick whether or not the listing changed.
interface ReworkHolds
{
    // Never throws, because a hold that stays one more tick is retried by the next one, and the tick's heads must not wait for it.
    public function releaseWhereMainMoved(string $project): void;
}
