<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;

// One answer for the rework and for the pick order, because a head that the pick takes as sent back must be one the rework accepts.
interface SentBackHeads
{
    // Only the current head counts, because a red run or a review of an older head says nothing about the work that is there now. One answer from one CI read, because a rerun that passes between two reads would hide an unspent merge of main.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function reworkOwedOn(string $project, OpenChange $change): ?OwedRework;
}
