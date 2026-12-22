<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;

// One answer for the rework and for the pick order, because a head that the pick takes as sent back must be one the rework accepts.
interface SentBackHeads
{
    // Only the current head counts, because a red run or a review of an older head says nothing about the work that is there now.
    /**
     * @throws ForgeReadFailed
     */
    public function isSentBack(string $project, OpenChange $change): bool;

    // Not while a check fails that the hand-over does not excuse, because that failure is the head's own and takes a counted rework first.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function owesMergeOfMain(string $project, OpenChange $change): bool;
}
