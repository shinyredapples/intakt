<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Lanes\Contract\AdmittedReviewHead;
use Intakt\Core\Watcher\Domain\HeadAdmission;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Plugin\Forge\Contract\OpenChange;

final readonly class SettleHead
{
    public function __construct(
        private HeadGate $gate,
        private StaleVerdicts $stale,
        private HeadsWithoutRound $withoutRound,
        private RoundStarts $starts,
        private CancelledHeadStatus $cancelled,
    ) {
    }

    public function settle(WatchedProject $project, HeadDecision $decision, ?AdmittedReviewHead $admitted): void
    {
        // First, because a fresh round replaces the stale row of a head that boots again, so the withdrawal it still owes must be taken before.
        $this->stale->withdrawOwed($project, $decision->change);
        $decision = $this->bootedIfGreen($project, $decision, $admitted);
        // One task for the whole settling, so the stale check and the round start see the same title read.
        $task = $project->taskAt($decision->change);

        if ($decision->startsRound()) {
            // Before the start, because a round withdrawn for a rewritten text no longer keeps its head started.
            $this->stale->noteRewrittenText($project, $decision->change, $task);
            $this->stale->noteMovedHead($project, $decision->change, $task);
            $this->starts->admittedAs($admitted)->startFor($project, $decision, $task);

            return;
        }

        // Recorded before the stale check, because that check reads the new head from the repository and a commit not fetched yet must not keep a pending head from waiting its interval.
        $this->withoutRound->record($project->name, $decision);
        // Right after the head's line and before the stale check, because that check keeps throwing while the repository cannot be read, and a cancelled head must not stay pending behind it; a refused status is logged, not thrown, so it skips nothing below.
        $this->cancelled->publishFor($project->name, $decision);
        // Withdrawn before the stale check, because that check throws when the repository cannot be read and the head's next boot may pass or crash, so a withdrawal not owed by then would never be sent.
        $this->stale->noteRefusedHead($project, $decision);
        $this->stale->noteRewrittenText($project, $decision->change, $task);
        $this->stale->noteMovedHead($project, $decision->change, $task);
        // Settled only after the stale check, because an unchanged listing never names the head again, so a failed check must leave it queued.
        $this->withoutRound->settled($project->name, $decision);
    }

    public function retryOwed(WatchedProject $project, OpenChange $head): void
    {
        $this->stale->withdrawOwed($project, $head);
        $this->stale->noteMovedHead($project, $head, $project->taskAt($head));
    }

    // Booted also when the head already has a round, because a head that stopped booting must lose the approvals that round gave it.
    // Not booted while a green head with no stored round waits for a slot, because nothing it could lose is held yet and the admission boots it before its round starts.
    private function bootedIfGreen(WatchedProject $project, HeadDecision $decision, ?AdmittedReviewHead $admitted): HeadDecision
    {
        if (!$decision->startsRound() || $this->waitsFreshForAdmission($project, $decision, $admitted)) {
            return $decision;
        }

        return $this->gate->admit($project, $decision);
    }

    private function waitsFreshForAdmission(WatchedProject $project, HeadDecision $decision, ?AdmittedReviewHead $admitted): bool
    {
        return !$admitted instanceof AdmittedReviewHead
            && !$decision->admittedByAge
            && HeadAdmission::Green === $decision->admission
            && $this->starts->isFreshHead($project, $decision->change);
    }
}
