<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Plugin\Forge\Contract\OpenChange;

// Asked by the watcher for every open change on every pass, because a hand-over at the review cycle limit that was never published (one from before it was, or whose write was lost) has no later event that would publish it.
interface ReviewCycleRecovery
{
    // Schedules the publication only when the newest hand-over of the change's current head is one at the cycle limit, no verdict came after it, and the forge does not show both of its answers yet.
    public function recoverFor(string $project, OpenChange $change): void;
}
