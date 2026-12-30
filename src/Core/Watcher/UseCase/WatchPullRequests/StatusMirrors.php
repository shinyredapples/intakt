<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Closure;
use Intakt\Core\Review\Contract\BootHandOverRecovery;
use Intakt\Core\Review\Contract\EarlyOwnerAskRecovery;
use Intakt\Core\Review\Contract\ReviewCycleRecovery;
use Intakt\Core\Review\Contract\ReviewRoundRecovery;
use Intakt\Core\Review\Contract\SizeHandOverRecovery;
use Intakt\Core\Review\Contract\VerdictPublicationRecovery;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\FindChangedPullRequests;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\RoundStatusMirror;
use Psr\Log\LoggerInterface;
use Throwable;

// Every pass, not only one whose heads changed, because a write skipped on a busy lock or a read that failed is repaired only by a later pass over the same listing; the owner's decision on a head is read in the same pass, because it is a comment or a review that changes no head.
final readonly class StatusMirrors
{
    public function __construct(
        private FindChangedPullRequests $find,
        private StartedRounds $rounds,
        private RoundStatusMirror $mirror,
        private OwnerApprovedHeads $approvals,
        private EarlyOwnerAskRecovery $earlyAsks,
        private ReviewCycleRecovery $recovery,
        private SizeHandOverRecovery $sizeRecovery,
        private BootHandOverRecovery $bootRecovery,
        private VerdictPublicationRecovery $publication,
        private ReviewRoundRecovery $roundRecovery,
        private LoggerInterface $logger,
    ) {
    }

    // After the head step, so a round it queued shows in the same tick, and also when that step failed, whose failure stays the one the tick reports.
    /**
     * @param Closure(): void $headStep
     *
     * @throws Throwable
     */
    public function reconcileAfter(WatchedProject $project, Closure $headStep): void
    {
        try {
            $headStep();
            // Boundary: the status pass still runs, because no label should wait on the heads, and the head step's failure is rethrown unchanged.
        } catch (Throwable $failure) {
            $this->reconcileBeside($project, $failure);

            throw $failure;
        }

        $this->reconcileEveryOpenWithRound($project);
    }

    private function reconcileBeside(WatchedProject $project, Throwable $headFailure): void
    {
        try {
            $this->reconcileEveryOpenWithRound($project);
            // Boundary: only logged, because the head step's failure is the one the tick reports.
        } catch (Throwable $failure) {
            $this->logger->error('The status pass of {project} failed after its head step failed: {reason}', ['project' => $project->name, 'reason' => $failure->getMessage(), 'head_failure' => $headFailure->getMessage(), 'exception' => $failure]);
        }
    }

    // One pull request that fails stops none of the others, and the first failure is rethrown at the end so the tick still reports it.
    /**
     * @throws Throwable
     */
    private function reconcileEveryOpenWithRound(WatchedProject $project): void
    {
        $first = null;

        foreach ($this->find->openOf($project->name) as $change) {
            $failure = $this->reconcileOne($project->name, $change);
            $first ??= $failure;
        }

        if ($first instanceof Throwable) {
            throw $first;
        }
    }

    // The label and the owner's decision apart, so a forge read of the decision that fails costs the label nothing, and the other way round. The decision first, so the label written after it already shows the status moving on, at the same head and in the same pass.
    private function reconcileOne(string $project, OpenChange $change): ?Throwable
    {
        $decision = $this->recordOwnerDecisionOf($project, $change);
        $question = $this->askAboutDecisionsOf($project, $change);
        // Not after a failed question step, because the earlier heads it could not show would pass as read; the next pass reads them.
        $earlier = $question instanceof Throwable ? null : $this->recordEarlierAnswersOf($project, $change);
        $label = $this->reconcileLabelOf($project, $change);
        $recovery = $this->recoverHandOverOf($project, $change);
        $size = $this->recoverSizeHandOverOf($project, $change);
        $boot = $this->recoverBootHandOverOf($project, $change);
        $verdict = $this->recoverVerdictOf($project, $change);
        $round = $this->recoverRoundOf($project, $change);

        return $decision ?? $question ?? $earlier ?? $label ?? $recovery ?? $size ?? $boot ?? $verdict ?? $round;
    }

    private function recordOwnerDecisionOf(string $project, OpenChange $change): ?Throwable
    {
        try {
            $this->approvals->recordFor($project, $change);

            return null;
            // Boundary: kept and returned like a label's failure, so the pass goes on with the next pull request and the next pass reads the decision again.
        } catch (Throwable $failure) {
            $this->logger->error('The owner decision on {change} of {project} was not read: {reason}', ['change' => $change->id->value, 'project' => $project, 'reason' => $failure->getMessage(), 'exception' => $failure]);

            return $failure;
        }
    }

    // After the decision is read, because a head the owner already decided is asked about no more; apart from the rest, because no CI, review or label may hold a question back.
    private function askAboutDecisionsOf(string $project, OpenChange $change): ?Throwable
    {
        try {
            $this->earlyAsks->recoverFor($project, $change);

            return null;
            // Boundary: kept and returned like a label's failure, so the pass goes on with the next pull request and the next pass asks again.
        } catch (Throwable $failure) {
            $this->logger->error('The owner was not asked about {change} of {project}: {reason}', ['change' => $change->id->value, 'project' => $project, 'reason' => $failure->getMessage(), 'exception' => $failure]);

            return $failure;
        }
    }

    // After the question step, because only its reading of the head shows which earlier heads share a decision with it.
    private function recordEarlierAnswersOf(string $project, OpenChange $change): ?Throwable
    {
        try {
            if ($this->approvals->recordEarlierFor($project, $change)) {
                // After every decision is recorded, because a hand-over to landing that sees this mark takes the ledger's answer as the owner's.
                $this->find->markOwnerRead($project, $change);
            }

            return null;
            // Boundary: kept and returned like a label's failure, so the pass goes on with the next pull request and the next pass reads the earlier heads again.
        } catch (Throwable $failure) {
            $this->logger->error('The owner decisions on earlier heads of {change} of {project} were not read: {reason}', ['change' => $change->id->value, 'project' => $project, 'reason' => $failure->getMessage(), 'exception' => $failure]);

            return $failure;
        }
    }

    private function reconcileLabelOf(string $project, OpenChange $change): ?Throwable
    {
        try {
            if ($this->rounds->hasRoundOf($project, $change)) {
                $this->mirror->reconcileOrThrow($project, $change->id);
            }

            return null;
            // Boundary: kept and returned, so the pass goes on with the next pull request and rethrows it once all were tried.
        } catch (Throwable $failure) {
            $this->logger->error('The status label of {change} of {project} was not reconciled: {reason}', ['change' => $change->id->value, 'project' => $project, 'reason' => $failure->getMessage(), 'exception' => $failure]);

            return $failure;
        }
    }

    // Apart from the label, because a hand-over at the cycle limit has no round to mirror, and a failed forge read costs the other parts nothing.
    private function recoverHandOverOf(string $project, OpenChange $change): ?Throwable
    {
        try {
            $this->recovery->recoverFor($project, $change);

            return null;
            // Boundary: kept and returned like a label's failure, so the pass goes on with the next pull request and the next pass looks again.
        } catch (Throwable $failure) {
            $this->logger->error('The review cycle hand-over of {change} of {project} was not looked at: {reason}', ['change' => $change->id->value, 'project' => $project, 'reason' => $failure->getMessage(), 'exception' => $failure]);

            return $failure;
        }
    }

    // Apart from the cycle hand-over, because a failed read of one answer must not keep the other from being caught up.
    private function recoverSizeHandOverOf(string $project, OpenChange $change): ?Throwable
    {
        try {
            $this->sizeRecovery->recoverFor($project, $change);

            return null;
            // Boundary: kept and returned like a label's failure, so the pass goes on with the next pull request and the next pass looks again.
        } catch (Throwable $failure) {
            $this->logger->error('The size hand-over of {change} of {project} was not looked at: {reason}', ['change' => $change->id->value, 'project' => $project, 'reason' => $failure->getMessage(), 'exception' => $failure]);

            return $failure;
        }
    }

    // Apart from the other hand-overs, because this is the only step that puts a failed boot's reason on the pull request, so no other step's failure may skip it.
    private function recoverBootHandOverOf(string $project, OpenChange $change): ?Throwable
    {
        try {
            $this->bootRecovery->recoverFor($project, $change);

            return null;
            // Boundary: kept and returned like a label's failure, so the pass goes on with the next pull request and the next pass looks again.
        } catch (Throwable $failure) {
            $this->logger->error('The failed boot hand-over of {change} of {project} was not looked at: {reason}', ['change' => $change->id->value, 'project' => $project, 'reason' => $failure->getMessage(), 'exception' => $failure]);

            return $failure;
        }
    }

    // Apart from the others, because a verdict whose publication failed must be retried also when the label or the hand-over read fails, and the other way round.
    private function recoverVerdictOf(string $project, OpenChange $change): ?Throwable
    {
        try {
            $this->publication->recoverFor($project, $change);

            return null;
            // Boundary: kept and returned like a label's failure, so the pass goes on with the next pull request and the next pass looks again.
        } catch (Throwable $failure) {
            $this->logger->error('The verdict publication of {change} of {project} was not retried: {reason}', ['change' => $change->id->value, 'project' => $project, 'reason' => $failure->getMessage(), 'exception' => $failure]);

            return $failure;
        }
    }

    // Apart from the others, because a round stranded before judgment must be taken up also when the label, the hand-over or the publication retry fails, and the other way round.
    private function recoverRoundOf(string $project, OpenChange $change): ?Throwable
    {
        try {
            $this->roundRecovery->recoverFor($project, $change);

            return null;
            // Boundary: kept and returned like a label's failure, so the pass goes on with the next pull request and the next pass looks again.
        } catch (Throwable $failure) {
            $this->logger->error('The review round of {change} of {project} was not recovered: {reason}', ['change' => $change->id->value, 'project' => $project, 'reason' => $failure->getMessage(), 'exception' => $failure]);

            return $failure;
        }
    }
}
