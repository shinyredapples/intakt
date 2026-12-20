<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Plugin\Forge\Contract\OpenChange;

// Asked by the watcher for every open change on every pass, because a hand-over at the review cycle limit that was never published (one from before it was, or whose write was lost) has no later event that would publish it.
interface ReviewCycleRecovery
{
    // Schedules only when the forge lacks an answer of the newest cycle hand-over, because a pass that finds both shown must leave the queue and the forge as they are.
    public function recoverFor(string $project, OpenChange $change): void;
}
