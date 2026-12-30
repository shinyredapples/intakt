<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\Land;

use DateTimeImmutable;
use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\MainConflicts;
use Intakt\Core\Git\Contract\PreparedMerge;
use Intakt\Core\Git\Contract\ProtectedHeads;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Merge\Domain\LandingRefusal;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Core\Merge\Infrastructure\LandingTurns;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\LandingBranches;

// Main is merged in only now, because every earlier merge would have cost the head another CI run (docs/design/05-architecture/08-merge.md, main is merged in last).
final readonly class LastMergeOfMain
{
    public function __construct(
        private LandingReadiness $readiness,
        private LandingBranches $branches,
        private ProtectedHeads $protected,
        private LandingSlots $slots,
        private LandingTurns $turns,
    ) {
    }

    // The landing itself when the head already holds main, and the recorded merge when CI must run on it first. Null when the turn ended during the slow reads, because the slot then belongs to the next holder.
    /**
     * @throws ForgeRateLimited
     * @throws OwnerAnswersNotRecorded
     */
    public function into(Land $land, DateTimeImmutable $readyAt): BranchMerge|string|LandingRefusal|null
    {
        $merge = $this->readiness->mergeOf($land, $readyAt);
        if ($this->slots->holderOf($land->project)?->turn !== $land->turn) {
            return null;
        }

        return $merge instanceof BranchMerge ? $this->mergedInto($land, $readyAt, $merge) : $merge;
    }

    /**
     * @throws ForgeRateLimited
     * @throws OwnerAnswersNotRecorded
     */
    private function mergedInto(Land $land, DateTimeImmutable $readyAt, BranchMerge $merge): BranchMerge|string|LandingRefusal|null
    {
        $prepared = $this->prepared($merge);
        if ($prepared instanceof LandingRefusal) {
            return $prepared;
        }

        return $prepared->isNeeded() ? $this->keepTheTurnForTheMerge($land, $prepared, $merge->main) : $this->readiness->landingOf($land, $readyAt, $merge);
    }

    // No registry list is configured yet, so every conflict is refused.
    private function prepared(BranchMerge $merge): PreparedMerge|LandingRefusal
    {
        try {
            $prepared = $this->branches->prepareMerge($merge);
        } catch (ForgeWriteFailed) {
            return LandingRefusal::MergeNotPrepared;
        }

        return match (true) {
            $prepared instanceof MainConflicts => LandingRefusal::MainConflicts,
            $this->touchesProtectedPaths($merge, $prepared) => LandingRefusal::ProtectedPaths,
            default => $prepared,
        };
    }

    // The merge as well as the approved head, because git carries an edit along when main renamed its file, so a clean merge can change a protected path the head never touched.
    private function touchesProtectedPaths(BranchMerge $merge, PreparedMerge $prepared): bool
    {
        if ($this->protected->ofLanding($merge)->touchesProtectedPaths()) {
            return true;
        }

        return $prepared->isNeeded() && $this->protected->ofLanding(new BranchMerge($merge->project, $merge->branch, $prepared->merged, $merge->mainBranch, $merge->main))->touchesProtectedPaths();
    }

    // Committed against this turn before the push, so the forge showing that commit keeps the verdicts, approval and place; null when the turn ended while git merged.
    private function keepTheTurnForTheMerge(Land $land, PreparedMerge $prepared, string $main): ?string
    {
        return $this->slots->inTurnOf($land->project, function () use ($land, $prepared, $main): ?string {
            if (!$this->slots->keepPreparedMerge($land->project, $land->turn, $prepared->merged)) {
                return null;
            }

            $this->slots->keepMergedMain($land->project, $land->turn, $main);
            $this->turns->record(LedgerEventKind::LandingMergePrepared, $land->project, ['change' => $land->change, 'head' => $land->head, 'merged' => $prepared->merged, 'turn' => $land->turn]);

            return $prepared->merged;
        });
    }
}
