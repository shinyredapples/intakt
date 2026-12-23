<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Contract;

// Carries nothing, because a listener reads the stalls again through StalledBlockers; dispatched only after the ledger holds the change, so that read sees it.
final readonly class StalledBlockersChanged
{
}
