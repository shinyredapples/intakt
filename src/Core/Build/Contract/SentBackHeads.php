<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;

// One answer for the rework and for the pick order, because a head that the pick takes as sent back must be one the rework accepts.
interface SentBackHeads
{
    // True when the current head has a failed check or a change request.
    /**
     * @throws ForgeReadFailed
     */
    public function isSentBack(string $project, OpenChange $change): bool;
}
