<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\ReplayDay;

use Intakt\Core\Outage\Contract\OutageStatus;
use Override;

// Never offline, because a replay shows what the holds and readings of a day decide, and the network of the moment it runs is not part of that day.
final readonly class OnlineThroughTheReplay implements OutageStatus
{
    #[Override]
    public function isOffline(): bool
    {
        return false;
    }
}
