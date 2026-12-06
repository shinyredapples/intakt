<?php

declare(strict_types=1);

namespace Intakt\Core\Outage\Infrastructure;

use Intakt\Core\Outage\Contract\Connectivity;
use Intakt\Core\Outage\Contract\OutageStatus;
use Intakt\Core\Outage\Contract\Reachability;
use Override;

// Asks the probes and not the outage rows, because outage_ended lands only on a resume poll after the network is back, and a start must not wait for that poll.
final readonly class ProbedOutageStatus implements OutageStatus
{
    public function __construct(
        private Connectivity $connectivity,
    ) {
    }

    // Asked anew on every start, because a kept answer would refuse starts after the network is back; offline, each question waits until every probe has failed, which delays only starts that would wait anyway.
    #[Override]
    public function isOffline(): bool
    {
        return Reachability::Offline === $this->connectivity->reachability();
    }
}
