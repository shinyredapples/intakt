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
use Intakt\Core\Merge\Domain\LandingRefusal;
use Intakt\Core\Merge\Infrastructure\LandingJobLocks;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Core\Merge\Infrastructure\LandingTurns;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\LandingBranches;
use Symfony\Component\Clock\ClockInterface;

// One delivery takes the head as far as the forge allows and a held job comes back for the rest, because CI on the merged head outlasts any worker's turn; the fast-forward of main comes with part 4 of #344.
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
        private MergedHead $mergedHead,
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
        $holder = $this->slots->holderOf($land->project);
        if ($holder?->turn !== $land->turn) {
            return;
        }

        $this->waitWhileMergesAreHeld($land);

        $readyAt = $this->slots->readyAtOf($land->project, $land->change, $land->head);
        if (!$readyAt instanceof DateTimeImmutable || !$this->slots->markJobStarted($land->project, $land->turn, $this->clock->now())) {
            return;
        }

        try {
            $this->landInItsTurn($land, $readyAt, $holder->mergeOfThisTurn());
        } catch (LandingTurnEnded) {
            // The slot belongs to another head by now, so this job has nothing left to land or to retry.
            return;
        } catch (ForgeRateLimited $limit) {
            // Kept in the slot, because a rate limit says nothing about the head.
            $this->comeBackLater($land, LandingHeld::untilReset($limit, $land->project, $this->clock->now()));
        }
    }

    // Before the job counts as started, so the timed check never takes a held job for a dead one.
    private function waitWhileMergesAreHeld(Land $land): void
    {
        $decision = $this->guard->decideMerge();
        if (!$decision->admits()) {
            throw LandingHeld::by($decision, $land->project);
        }
    }

    // A turn that already recorded its merge goes on with it, so a job delivered again never merges main twice.
    private function landInItsTurn(Land $land, DateTimeImmutable $readyAt, ?string $merged): void
    {
        $merged ??= $this->mergeMainInLast($land, $readyAt);
        if (null === $merged) {
            return;
        }

        $outcome = $this->mergedHead->outcomeOf($land, $readyAt, $merged);
        if (null === $outcome) {
            $this->comeBackLater($land, LandingHeld::untilTheMergedHeadIsDecided($land->project));

            return;
        }

        $this->giveTheSlotBack($land, $outcome);
    }

    // Null when nothing is left to publish, because the head was handed off or refused, or its turn ended during the slow reads and the slot belongs to the next holder.
    private function mergeMainInLast(Land $land, DateTimeImmutable $readyAt): ?string
    {
        $merge = $this->readiness->mergeOf($land, $readyAt);
        if ($this->slots->holderOf($land->project)?->turn !== $land->turn) {
            return null;
        }

        $outcome = $merge instanceof BranchMerge ? $this->mergeMainIn($merge) : $merge;
        if ($outcome instanceof PreparedMerge) {
            return $this->keepTheTurnForTheMerge($land, $outcome);
        }

        $this->giveTheSlotBack($land, $outcome);

        return null;
    }

    // A head that already holds main is handed off as it is; no registry list is configured yet, so every conflict is refused.
    private function mergeMainIn(BranchMerge $merge): PreparedMerge|LandingRefusal|LandingRelease
    {
        try {
            $prepared = $this->branches->prepareMerge($merge);
        } catch (ForgeWriteFailed) {
            return LandingRefusal::MergeNotPrepared;
        }

        return match (true) {
            $prepared instanceof MainConflicts => LandingRefusal::MainConflicts,
            $prepared->isNeeded() => $prepared,
            default => LandingRelease::Merged,
        };
    }

    // Committed against this turn before the push, so the forge showing that commit keeps the verdicts, approval and place; null when the turn ended while git merged.
    private function keepTheTurnForTheMerge(Land $land, PreparedMerge $prepared): ?string
    {
        return $this->slots->inTurnOf($land->project, function () use ($land, $prepared): ?string {
            if (!$this->slots->keepPreparedMerge($land->project, $land->turn, $prepared->merged)) {
                return null;
            }

            $this->turns->record(LedgerEventKind::LandingMergePrepared, $land->project, ['change' => $land->change, 'head' => $land->head, 'merged' => $prepared->merged]);

            return $prepared->merged;
        });
    }

    // Commit the record and release together so a retry after a crash cannot record the outcome twice.
    private function giveTheSlotBack(Land $land, LandingRefusal|LandingRelease $outcome): void
    {
        $this->slots->inTurnOf($land->project, function () use ($land, $outcome): void {
            $holder = $this->slots->holderOf($land->project);
            if ($holder?->turn !== $land->turn || !$this->slots->freeTurn($land->project, $land->turn)) {
                return;
            }

            $this->recordTheOutcome($land, $outcome);
            $this->turns->handOnFreed($holder, $outcome instanceof LandingRefusal ? LandingRelease::NoLongerReady : $outcome);
        });
    }

    // A failed merged head has no line of its own, because its release already names the reason.
    private function recordTheOutcome(Land $land, LandingRefusal|LandingRelease $outcome): void
    {
        if ($outcome instanceof LandingRefusal) {
            $this->turns->record(LedgerEventKind::LandingRefused, $land->project, ['change' => $land->change, 'head' => $land->head, 'cause' => $outcome->value]);
        }

        if (LandingRelease::Merged === $outcome) {
            $this->turns->record(LedgerEventKind::LandingHandedOff, $land->project, ['change' => $land->change, 'head' => $land->head]);
        }
    }

    // The start mark goes first, because a waiting job holds no lock and the timed check would take it for a dead one. A turn that ended during the slow reads is not retried, because its job has nothing left to land.
    private function comeBackLater(Land $land, LandingHeld $held): void
    {
        if ($this->slots->holderOf($land->project)?->turn !== $land->turn) {
            return;
        }

        $this->slots->markJobWaiting($land->project, $land->turn);

        throw $held;
    }
}
