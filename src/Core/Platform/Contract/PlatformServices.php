<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\Contract;

// The container ids and parameter names several modules share, so config and code never spell one twice.
final readonly class PlatformServices
{
    public const string GITLEAKS = 'intakt.gitleaks';

    public const string ASYNC_DELIVERY_LOCKS = 'intakt.async_delivery_locks';

    public const string ASYNC_RECOVERY_SKIPS = 'intakt.async_recovery_skips';

    public const string ASYNC_RECEIVER = 'intakt.async_receiver';
}
