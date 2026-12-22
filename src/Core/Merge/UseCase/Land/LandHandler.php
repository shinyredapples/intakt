<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\Land;

use DateTimeImmutable;
use Intakt\Core\Budget\Contract\StartGuard;
use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\MainConflicts;
use Intakt\Core\Git\Contract\PreparedMerge;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Merge\Contract\LandingRelease;
use Intakt\Core\Merge\Domain\ChangeHead;
use Intakt\Core\Merge\Domain\LandingRefusal;
use Intakt\Core\Merge\Infrastructure\LandingJobLocks;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Core\Merge\Infrastructure\LandingTurns;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\LandingBranches;
use Symfony\Component\Clock\ClockInterface;

// Re-reads, merges main into the branch and records the hand-off or the prepared merge, because part 4 of #5315 adds the publication of that merge and the fast-forward.
#[AsCommandHandler(handles: Land::class)]
final readonly class LandHandler
{
    public function __construct(
        private LandingSlots $slots,
        private LandingTurns $turns,
        private LandingJobLocks $locks,
        private ClockInterface $clock,
        private StartGuard $guard,
        private LandingReadiness $readiness,
        private LandingBranches $branches,
    ) {
    }

    public function __invoke(Land $land): void
    {
        $lock = $this->locks->acquireFor($land->project);

        try {
            $this->land($land);
        } finally {
            $lock->release();
        }
    }

    // The forge reads run outside the transaction, so a slow forge never holds the project's row lock; the turn check at the end keeps a stale job off a newer turn.
    private function land(Land $land): void
    {
        if (!$this->holdsTheTurn($land)) {
            return;
        }

        $this->waitWhileMergesAreHeld($land);

        $readyAt = $this->slots->readyAtOf($land->project, $land->change, $land->head);
        if (!$readyAt instanceof DateTimeImmutable || !$this->slots->markJobStarted($land->project, $land->turn, $this->clock->now())) {
            return;
        }

        $merge = $this->readAgain($land, $readyAt);
        // The reads are slow, so a job whose turn ended meanwhile leaves the branch to the next holder.
        if (!$this->holdsTheTurn($land)) {
            return;
        }

        $outcome = $merge instanceof BranchMerge ? $this->mergeMainIn($merge) : $merge;
        $this->slots->inTurnOf($land->project, fn () => $outcome instanceof PreparedMerge ? $this->keepTheTurnForTheMerge($land, $outcome) : $this->recordTheOutcomeAndGiveTheSlotBack($land, $outcome));
    }

    // A turn that already prepared its merge of main waits for that merge, so a redelivered job neither merges again nor counts as started.
    private function holdsTheTurn(Land $land): bool
    {
        $holder = $this->slots->holderOf($land->project);

        return $holder?->turn === $land->turn && null === $holder->mergeOfThisTurn();
    }

    // Before the job counts as started, so the timed check never takes a held job for a dead one.
    private function waitWhileMergesAreHeld(Land $land): void
    {
        $decision = $this->guard->decideMerge();
        if (!$decision->admits()) {
            throw LandingHeld::by($decision, $land->project);
        }
    }

    // A rate limit says nothing about the head, so the head keeps the slot and the job waits for the reset instead of being refused.
    private function readAgain(Land $land, DateTimeImmutable $readyAt): BranchMerge|LandingRefusal
    {
        try {
            return $this->readiness->mergeOf($land, $readyAt);
        } catch (ForgeRateLimited $limit) {
            $this->slots->markJobWaiting($land->project, $land->turn);

            throw LandingHeld::untilReset($limit, $land->project, $this->clock->now());
        }
    }

    // Null when the head already holds main, so it is handed off as it is; no registry list is configured yet, so every conflict is refused.
    private function mergeMainIn(BranchMerge $merge): PreparedMerge|LandingRefusal|null
    {
        try {
            $prepared = $this->branches->prepareMerge($merge);
        } catch (ForgeWriteFailed) {
            return LandingRefusal::MergeNotPrepared;
        }

        return match (true) {
            $prepared instanceof MainConflicts => LandingRefusal::MainConflicts,
            $prepared->isNeeded() => $prepared,
            default => null,
        };
    }

    // The head keeps the slot for its clean merge, because publishing it, CI on it and the fast-forward come with part 4 of #5315; recorded against this turn before anything is pushed, so the forge showing that commit keeps the verdicts, approval and place.
    private function keepTheTurnForTheMerge(Land $land, PreparedMerge $prepared): void
    {
        if (!$this->slots->keepPreparedMerge($land->project, $land->turn, $prepared->merged)) {
            return;
        }

        $this->turns->record(LedgerEventKind::LandingMergePrepared, $land->project, ['change' => $land->change, 'head' => $land->head, 'merged' => $prepared->merged]);
    }

    // Commit the record and release together so a retry after a crash cannot record the outcome twice.
    private function recordTheOutcomeAndGiveTheSlotBack(Land $land, ?LandingRefusal $refusal): void
    {
        if (!$this->slots->freeTurn($land->project, $land->turn)) {
            return;
        }

        $landing = new ChangeHead($land->project, $land->change, $land->head);
        if ($refusal instanceof LandingRefusal) {
            $this->turns->record(LedgerEventKind::LandingRefused, $land->project, ['change' => $land->change, 'head' => $land->head, 'cause' => $refusal->value]);
            $this->turns->handOnFreed($landing, LandingRelease::NoLongerReady);

            return;
        }

        $this->turns->record(LedgerEventKind::LandingHandedOff, $land->project, ['change' => $land->change, 'head' => $land->head]);
        $this->turns->handOnFreed($landing, LandingRelease::Merged);
    }
}
