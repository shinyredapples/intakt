<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\Contract;

// The container ids and parameter names several modules share, so config and code never spell one twice.
final readonly class PlatformServices
{
    public const string GITLEAKS = 'intakt.gitleaks';
    public const string ASYNC_DELIVERY_LOCKS = 'intakt.async_delivery_locks';
    public const string ASYNC_REDELIVER_TIMEOUT = 'intakt.async_redeliver_timeout';
    public const string SCHEDULE_CHECKPOINTS = 'intakt.schedule_checkpoints';
}
