<?php

declare(strict_types=1);

namespace Intakt\Tests\Support;

use Intakt\Core\Outage\Contract\OutageStatus;
use Override;

// Stands in for the outage state, because a test flips it between two steps to force the order it proves.
final class FlippableOutageStatus implements OutageStatus
{
    public function __construct(
        public bool $offline = false,
    ) {
    }

    #[Override]
    public function isOffline(): bool
    {
        return $this->offline;
    }
}
