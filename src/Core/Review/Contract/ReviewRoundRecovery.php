<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Plugin\Forge\Contract\OpenChange;

// Asked by the watcher for every open change on every pass, because a round stranded before judgment (a restart that lost a reviewer's message or the judging) has no later event that would go on with it.
interface ReviewRoundRecovery
{
    // Queues the missing work only for the newest round of the change's current head, and only when its pause is over, because a pass that comes sooner must leave the queue as it is.
    public function recoverFor(string $project, OpenChange $change): void;
}
