<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\ResumeInterruptedSteps;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Outage\Contract\Connectivity;
use Intakt\Core\Outage\Contract\Reachability;
use LogicException;
use Override;

// Passes, but a reviewer records a new outage while the probes run, the order a passing check must not close.
final readonly class OutageDuringTheCheck implements Connectivity
{
    public function __construct(
        private Ledger $ledger,
    ) {
    }

    #[Override]
    public function reachability(): Reachability
    {
        return $this->ledger->append(new LedgerEvent(LedgerEventKind::OutageBegan, '{}', 'round-2'))->succeeded() ? Reachability::Online : throw new LogicException('the test ledger refused the outage');
    }
}
