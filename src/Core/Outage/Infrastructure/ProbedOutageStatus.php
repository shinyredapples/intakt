<?php

declare(strict_types=1);

namespace Intakt\Core\Outage\Infrastructure;

use Intakt\Core\Outage\Contract\Connectivity;
use Intakt\Core\Outage\Contract\OutageStatus;
use Intakt\Core\Outage\Contract\Reachability;
use Override;

// Asks the probes and not the outage_began rows, because the start gate needs only the answer of now, and a status read from the ledger would have to match every outage_began with its outage_ended.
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
