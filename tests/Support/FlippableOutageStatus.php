<?php

declare(strict_types=1);

namespace Intakt\Tests\Support;

use Closure;
use Intakt\Core\Outage\Contract\OutageStatus;
use Override;

// Stands in for the outage state, because a test flips it between two steps to force the order it proves.
final class FlippableOutageStatus implements OutageStatus
{
    // What another worker does while the question is asked, because a round start asks it as its first step.
    public ?Closure $whenAsked = null;

    public function __construct(
        public bool $offline = false,
    ) {
    }

    #[Override]
    public function isOffline(): bool
    {
        ($this->whenAsked ?? static fn (): null => null)();

        return $this->offline;
    }
}
