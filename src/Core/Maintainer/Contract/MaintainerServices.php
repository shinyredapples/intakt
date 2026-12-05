<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Contract;

// The container parameter names of this module, so config and code never spell one twice.
final readonly class MaintainerServices
{
    public const string URGENT_SHARE = 'intakt.maintainer.urgent_share';
    public const string SCHEDULE_STATE = 'intakt.maintainer.schedule_state';
    public const string SCHEDULE_LOCK = 'intakt.maintainer.schedule_lock';
}
