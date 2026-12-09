<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Lanes\Contract\AdmittedReviewHead;
use Intakt\Core\Lanes\Contract\ReviewLaneQueue;
use Intakt\Core\Watcher\Domain\HeadDecision;

final readonly class SettleHead
{
    public function __construct(
        private HeadGate $gate,
        private StaleVerdicts $stale,
        private HeadsWithoutRound $withoutRound,
        private RoundStarts $starts,
        private ReviewLaneQueue $reviewLane,
    ) {
    }

    // Only a head the review lane admitted starts a round, so green CI alone never does; a green head the lane did not admit stays due like a deferred start, and the next tick asks the lane again.
    public function settle(WatchedProject $project, HeadDecision $decision, ?AdmittedReviewHead $admitted): void
    {
        // First, because a fresh round replaces the stale row of a head that boots again, so the withdrawal it still owes must be taken before.
        $this->stale->withdrawOwed($project, $decision->change);
        $decision = $this->booted($project, $decision, $admitted);

        if ($admitted instanceof AdmittedReviewHead && $decision->startsRoundOnceAdmitted()) {
            $this->stale->noteMovedHead($project, $decision->change);
            $this->starts->startFor($project, $decision, $admitted);

            return;
        }

        if ($decision->startsRound()) {
            $this->stale->noteMovedHead($project, $decision->change);
            $this->starts->waitForTheLane($project, $decision);

            return;
        }

        // Recorded before the stale check, because that check reads the new head from the repository and a commit not fetched yet must not keep a pending head from waiting its interval.
        $this->withoutRound->record($project->name, $decision);
        // Withdrawn before the stale check, because that check throws when the repository cannot be read and the head's next boot may pass or crash, so a withdrawal not owed by then would never be sent.
        $this->stale->noteRefusedHead($project, $decision);
        $this->stale->noteMovedHead($project, $decision->change);
        $this->releaseTheCap($project, $decision);
        // Settled only after the stale check, because an unchanged listing never names the head again, so a failed check must leave it queued.
        $this->withoutRound->settled($project->name, $decision);
    }

    // Every green head, also one the lane did not admit or one that already has a round, because a head that stopped booting must lose the approvals that round gave it; a pending head only once admitted, because the boot runs before any reviewer.
    private function booted(WatchedProject $project, HeadDecision $decision, ?AdmittedReviewHead $admitted): HeadDecision
    {
        $boots = $decision->startsRound() || ($admitted instanceof AdmittedReviewHead && $decision->startsRoundOnceAdmitted());

        return $boots ? $this->gate->admit($project, $decision) : $decision;
    }

    // Before the head is settled, because a settled head is never offered to the lane again, so a finished mark a look wrote would hold the review cap until the next push; a failed write leaves the head pending for the next tick.
    private function releaseTheCap(WatchedProject $project, HeadDecision $decision): void
    {
        if ($decision->goesBack()) {
            $this->reviewLane->clearFinished($project->name, $decision->change->id, $decision->change->head);
        }
    }
}
