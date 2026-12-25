<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Plugin\Forge\Contract\OpenChange;

// Asked by the watcher for every open change on every pass, right after the pass settled its heads, because a head handed back for a failed boot is not looked at again: the pass that hands it back queues its answer, and a later one queues an answer that was lost or is older than this release.
interface BootHandOverRecovery
{
    // Schedules only when the forge lacks a part of the answer, because a pass that finds the comment and the status shown must leave the queue and the forge as they are.
    public function recoverFor(string $project, OpenChange $change): void;
}
