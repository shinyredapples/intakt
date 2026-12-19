<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

// The container parameter names of this module, so config and code never spell one twice.
final readonly class LanesServices
{
    public const string WEEKLY_SHARES = 'intakt.lanes.weekly_shares';
    public const string HEADS_IN_FLIGHT = 'intakt.lanes.heads_in_flight';
    public const string REVIEW_CAP = 'intakt.lanes.review_cap';
    public const string REVIEW_CYCLE_LIMIT = 'intakt.lanes.review_cycle_limit';
    public const string REVIEW_SLOTS = 'intakt.lanes.review_slots';
    public const string UNRECORDED_REVIEW_CYCLE_LIMIT = 'intakt.lanes.unrecorded_review_cycle_limit';
}
