<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Contract;

// The container parameter and service names of this module, so config and code never spell one twice.
final readonly class MaintainerServices
{
    public const string URGENT_SHARE = 'intakt.maintainer.urgent_share';
    public const string MAIN_AUDIT_LOOKS = 'intakt.maintainer.main_audit_looks';
}
