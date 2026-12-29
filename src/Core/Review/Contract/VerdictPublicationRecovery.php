<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Plugin\Forge\Contract\OpenChange;

// Asked by the watcher for every open change on every pass, because a verdict that was judged but never published (a refused write, a lost queue entry, a restart), or whose request to the owner waits for the head to be ready, has no later event that would publish it.
interface VerdictPublicationRecovery
{
    // Queues a retry only for the newest judged round of the change's current head, and only when its pause is over, because a pass that comes sooner must leave the queue as it is.
    public function recoverFor(string $project, OpenChange $change): void;
}
