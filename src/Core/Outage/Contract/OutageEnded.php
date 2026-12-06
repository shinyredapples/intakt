<?php

declare(strict_types=1);

namespace Intakt\Core\Outage\Contract;

use DateTimeImmutable;
use Intakt\Core\Outage\Domain\OutageState;

// The online state goes on the ledger, because the outage state is read only from there: its newest outage row says whether an outage is open.
final readonly class OutageEnded
{
    public function __construct(
        public Reachability $reachability,
        public DateTimeImmutable $since,
    ) {
    }

    public static function online(DateTimeImmutable $now): self
    {
        $state = new OutageState(Reachability::Online, $now);

        return new self($state->reachability, $state->since);
    }
}
