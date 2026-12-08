<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Domain;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Budget\Contract\Holds;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Contract\StartDecision;
use Intakt\Core\Budget\Contract\StartGuard;
use Intakt\Core\Outage\Contract\OutageStatus;
use Intakt\Core\Watchdog\Contract\Halts;
use Override;

final readonly class BudgetGuard implements StartGuard
{
    public function __construct(
        private Holds $holds,
        private CeilingStartGuard $ceilings,
        private OutageWatch $outages,
        private Halts $halts,
        private OutageStatus $network,
    ) {
    }

    // A watchdog halt wins over every hold, because only the owner lifts it; an outage comes next, because it is a wait that ends by itself and says nothing about the account; any standing card refuses, since a start names no project yet.
    #[Override]
    public function decide(Account $account, int $callsRunning): StartDecision
    {
        $this->outages->watch($account);
        $shared = array_first($this->holds->sharedInEffect());

        return match (true) {
            $this->isHalted() => StartDecision::Halted,
            $this->network->isOffline() => StartDecision::Offline,
            $shared instanceof SharedHold => $shared->decision(),
            $this->holds->isCoolingDown($account) => StartDecision::CoolingDown,
            default => $this->ceilings->decide($account, $callsRunning),
        };
    }

    // Merging calls no model, so an approved head still lands through any account's cooldown and the shared holds that let merges through, but never through a halt.
    #[Override]
    public function decideMerge(): StartDecision
    {
        if ($this->isHalted()) {
            return StartDecision::Halted;
        }

        $holding = array_find($this->holds->sharedInEffect(), static fn (SharedHold $hold): bool => $hold->holdsMerges());

        return $holding?->decision() ?? StartDecision::Start;
    }

    // Only the outage, a deploy's drain and a pause, because a round has no account whose holds or ceilings could judge it, and the account ranking judges those when a reviewer calls a model; a pause promises that nothing new starts, and an owner's drain lets the review lane run.
    #[Override]
    public function decideRound(): StartDecision
    {
        return match (true) {
            $this->network->isOffline() => StartDecision::Offline,
            $this->holds->closesRounds() => StartDecision::Draining,
            in_array(SharedHold::Pause, $this->holds->sharedInEffect(), true) => StartDecision::Paused,
            default => StartDecision::Start,
        };
    }

    private function isHalted(): bool
    {
        return [] !== $this->halts->standing();
    }
}
