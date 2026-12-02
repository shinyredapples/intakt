<?php

declare(strict_types=1);

namespace Intakt\Core\Outage\Infrastructure;

use Intakt\Core\Outage\Contract\Connectivity;
use Intakt\Core\Outage\Contract\OutageStatus;
use Intakt\Core\Outage\Contract\Reachability;
use Override;

// Asks the probes and not the outage_began rows, because nothing writes outage_ended yet, so a status read from the ledger would stay offline for good after the first outage.
final readonly class ProbedOutageStatus implements OutageStatus
{
    public function __construct(
        private Connectivity $connectivity,
    ) {
    }

    #[Override]
    public function isOffline(): bool
    {
        return Reachability::Offline === $this->connectivity->reachability();
    }
}
