<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Lanes\Contract\AdmittedReviewHead;
use Intakt\Core\Watcher\Domain\BootRetryState;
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
        private BootRetries $retries,
    ) {
    }

    public function settle(WatchedProject $project, HeadDecision $decision, ?AdmittedReviewHead $admitted): void
    {
        // First, because a fresh round replaces the stale row of a head that boots again, so the withdrawal it still owes must be taken before.
        $this->stale->withdrawOwed($project, $decision->change);
        // Before a retry can be promised, because a line of the old round written after the promise would pass for the round the retry started.
        $this->starts->recordQueuedAt($project, $decision->change);
        $this->withdrawBeforeTheRetry($project, $decision);
        $decision = $this->bootedIfGreen($project, $decision, $admitted);
        // Before a round can start, because a start that is refused leaves the head waiting for a reviewer and no longer for main.
        $this->starts->noteWaitForMain($decision, $admitted);
        // One task for the whole settling, so the stale check and the round start see the same title read.
        $task = $project->taskAt($decision->change);

        if ($decision->startsRound()) {
            // Before the start, because a round withdrawn for a rewritten text no longer keeps its head started.
            $this->stale->noteRewrittenText($project, $decision->change, $task);
            $this->forgetWritesBeforeAFreshRound($project, $decision->change, $admitted);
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
        $this->withdrawAndHandBack($project, $decision);
        $this->stale->noteRewrittenText($project, $decision->change, $task);
        $this->stale->noteMovedHead($project, $decision->change, $task);
        // Settled only after the stale check, because an unchanged listing never names the head again, so a failed check must leave it queued.
        $this->withoutRound->settled($project->name, $decision);
    }

    /**
     * @throws VerdictsWithdrawalRefused
     */
    public function withdrawOwed(WatchedProject $project, OpenChange $head): void
    {
        $this->stale->withdrawOwed($project, $head);
    }

    public function retryOwed(WatchedProject $project, OpenChange $head): void
    {
        $this->withdrawOwed($project, $head);
        $this->stale->noteMovedHead($project, $head, $project->taskAt($head));
    }

    // Owed again here, because the promise is stored before the withdrawal, so a settling that stopped between the two left the approval standing and no round start would replace it; once withdrawn, the retry starts a fresh round like any other.
    private function withdrawBeforeTheRetry(WatchedProject $project, HeadDecision $decision): void
    {
        $retry = $this->retries->of($project->name, $decision->change);

        if (BootRetryState::Owed === $retry->state) {
            $this->stale->noteRefusedHead($project, $decision->sentBackFor($retry->failure()));
            $this->stale->withdrawOwed($project, $decision->change);
        }
    }

    // Booted also when the head already has a round, because a head that stopped booting must lose its approvals; a fresh head, or one asked to retry its review, holds none while it waits for a slot, so the admission boots it.
    private function bootedIfGreen(WatchedProject $project, HeadDecision $decision, ?AdmittedReviewHead $admitted): HeadDecision
    {
        if (!$decision->startsRound() || $this->waitsForAdmission($project, $decision, $admitted)) {
            return $decision;
        }

        return $this->gate->admit($project, $decision);
    }

    // A promised boot retry and a requested review retry wait for their slot like a fresh head, also after a withdrawn round, because without one the boot could start no round and would run again on every tick; an exhausted boot retry needs no slot, because the head is handed back without a boot.
    private function waitsForAdmission(WatchedProject $project, HeadDecision $decision, ?AdmittedReviewHead $admitted): bool
    {
        if ($admitted instanceof AdmittedReviewHead || !$decision->hasGreenCi()) {
            return false;
        }

        return match ($this->retries->of($project->name, $decision->change)->state) {
            BootRetryState::Owed => true,
            BootRetryState::Exhausted => false,
            BootRetryState::Available, BootRetryState::Spent => $this->starts->canWaitForAdmission($project, $decision->change),
        };
    }

    // Before the moved-head check, because that check reads the pull request's text for the fresh round, and a section written after that read must stay known as Intakt's; only for a head that can start, because a round that stays still needs the records.
    private function forgetWritesBeforeAFreshRound(WatchedProject $project, OpenChange $change, ?AdmittedReviewHead $admitted): void
    {
        if ($admitted instanceof AdmittedReviewHead && $this->starts->startsAfresh($project, $change)) {
            $this->stale->forgetWritesOn($project, $change);
        }
    }

    // Handed back in finally, because a failed boot needs an owner whether or not Review takes the withdrawal now (issue #5418); a refused withdrawal stays owed, throws and leaves the head pending, so the next settling sends it again.
    private function withdrawAndHandBack(WatchedProject $project, HeadDecision $decision): void
    {
        try {
            $this->stale->withdrawOwed($project, $decision->change);
        } finally {
            $this->withoutRound->handBackFailedBoot($project->name, $decision);
        }
    }
}
