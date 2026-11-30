<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

// The container parameter names of this module, so config and code never spell one twice.
final readonly class LanesServices
{
    // Each watched project's weekly share in percent (0 to 100), keyed by the project's name.
    public const string WEEKLY_SHARES = 'intakt.lanes.weekly_shares';
}
