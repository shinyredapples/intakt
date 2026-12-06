<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

// The container parameter names of this module, so config and code never spell one twice.
final readonly class LanesServices
{
    public const string WEEKLY_SHARES = 'intakt.lanes.weekly_shares';
    // The lock name of the review lane's admission, one for the whole install, because the review slots are counted across every project.
    public const string REVIEW_LANE_LOCK = 'intakt.lanes.review_lane';
}
