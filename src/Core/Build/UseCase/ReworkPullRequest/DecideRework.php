<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Closure;
use Intakt\Core\Build\Contract\FailedCheck;
use Intakt\Core\Build\Domain\ReworkRefusal;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\ChangeEscalations;
use Intakt\Core\Review\Contract\EscalationStillPending;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OpenChanges;
use Symfony\Component\Lock\LockFactory;

// Decides and records only, because the command builds and hands over around it: nothing here merges, reviews, labels or schedules (#4394, D5).
final readonly class DecideRework
{
    // Three, because a fourth rework run of one pull request goes to a person instead (#4394, D4).
    public const int MAX_RUNS = 3;

    public function __construct(
        private OpenChanges $changes,
        private OpenedByThisInstall $openings,
        private SentBackHead $sentBack,
        private ReworkRuns $runs,
        private LockFactory $locks,
        private ChangeEscalations $escalations,
        private HeldHeads $holds,
        private BlockerMergeRequests $blockerMerges,
    ) {
    }

    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws ReworkNotDecided
     */
    public function decide(ReworkRequest $request): ReworkDecision
    {
        $change = $this->openChangeOf($request);

        if (!$change instanceof OpenChange) {
            return $this->refuse($request, null, ReworkRefusal::NotOpen);
        }

        if (!$this->openings->isOpenedHere($request->project, $change)) {
            return $this->refuse($request, $change, ReworkRefusal::NotOpenedByIntakt);
        }

        $failedChecks = $this->sentBack->failedChecksOf($request->project, $change);
        $askedToChange = $this->sentBack->isAskedToChange($request->project, $change);

        return $this->underDecisionLock(
            $request,
            $change,
            fn (): ReworkDecision => $this->mergeAfterBlocker($request, $change)
                ?? ($this->isSentBack($request, $change, $failedChecks, $askedToChange) ? $this->nextRun($request, $change, $failedChecks) : $this->refuse($request, $change, ReworkRefusal::NothingToRework)),
        );
    }

    // A head handed on after its blocker merged is never reworked for its red runs, because they tested a main without the fix; only a review that asks for changes sends it back (docs/design/05-architecture/08-merge.md#blockers).
    /**
     * @param list<FailedCheck> $failedChecks
     */
    private function isSentBack(ReworkRequest $request, OpenChange $change, array $failedChecks, bool $askedToChange): bool
    {
        if ($askedToChange) {
            return true;
        }

        return [] !== $failedChecks && !$this->blockerMerges->isRecordedFor($request->project, $change->id, $change->head);
    }

    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    private function openChangeOf(ReworkRequest $request): ?OpenChange
    {
        return array_find(
            $this->changes->listOpen($request->project, null)->changes(),
            static fn (OpenChange $change): bool => (string) $request->number === ChangeAddress::pullRequestNumber($change->id->value),
        );
    }

    /**
     * @throws ReworkNotDecided
     */
    private function refuse(ReworkRequest $request, ?OpenChange $change, ReworkRefusal $refusal): ReworkDecision
    {
        $this->runs->recordRefused($request, $change, $refusal);

        return ReworkDecision::refused($refusal);
    }

    /**
     * @param list<FailedCheck> $failedChecks
     *
     * @throws ReworkNotDecided
     */
    private function nextRun(ReworkRequest $request, OpenChange $change, array $failedChecks): ReworkDecision
    {
        $runs = $this->runs->countOf($change);

        if ($runs >= self::MAX_RUNS) {
            $this->runs->recordLimitReached($request, $change, $runs);

            return ReworkDecision::limitReached($change);
        }

        $accepted = ReworkDecision::accepted($runs + 1, $change, $failedChecks)->spending($this->holds->unspentReleaseOf($request->project, $change));
        $this->runs->recordAccepted($request, $change, $accepted);

        return $accepted;
    }

    // Read under the decision lock and spent by the accepted row, so two requests for the same hand-over start one merge of main; first, because the head's red runs, which a send-back would answer, tested a main without the blocker's fix.
    /**
     * @throws ReworkNotDecided
     */
    private function mergeAfterBlocker(ReworkRequest $request, OpenChange $change): ?ReworkDecision
    {
        $handOver = $this->blockerMerges->unspentOf($request->project, $change);
        $mergeCommit = $handOver instanceof RecordedEvent ? BlockerMergeRequests::mergeCommitOf($handOver) : null;

        if (!$handOver instanceof RecordedEvent || !$mergeCommit instanceof CommitId) {
            return null;
        }

        $accepted = ReworkDecision::mergeAfterBlocker($change, $handOver->id->toRfc4122(), $mergeCommit);
        $this->runs->recordAccepted($request, $change, $accepted);

        return $accepted;
    }

    // The count and the record under one lock without waiting, because two decisions that both read two runs would each accept a third; named by the pull request's canonical address, so a project pointed at another repository shares no count with it.
    /**
     * @param Closure(): ReworkDecision $decision
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws ReworkNotDecided
     */
    private function underDecisionLock(ReworkRequest $request, OpenChange $change, Closure $decision): ReworkDecision
    {
        $lock = $this->locks->createLock(ReworkRuns::subjectOf($change));

        if (!$lock->acquire()) {
            throw ReworkNotDecided::busy($request);
        }

        try {
            $this->confirmUnmoved($request, $change);

            // Before nothing_to_rework and the run limit, because a later approval leaves the hand-over in force and no build starts while that head is the latest (docs/design/05-architecture/07-reviews.md#review-convergence).
            if ($this->handedOverAtReviewBudget($request, $change)) {
                return $this->refusedAtReviewBudget($request, $change);
            }

            // Under the lock a release takes, before the run count, so a held head uses up no run and a hold released meanwhile is read whole.
            if ($this->holds->isHeld($request->project, $change)) {
                return $this->refuse($request, $change, ReworkRefusal::Held);
            }

            return $decision();
        } finally {
            $lock->release();
        }
    }

    // Read again under the lock, because a push while the CI was read leaves the checked head behind, and its run would be counted for work that is no longer there.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws ReworkNotDecided
     */
    private function confirmUnmoved(ReworkRequest $request, OpenChange $checked): void
    {
        $current = $this->openChangeOf($request);

        if (!$current instanceof OpenChange || !ChangeAddress::sameChange($current->id->value, $checked->id->value) || !$current->head->equals($checked->head)) {
            throw ReworkNotDecided::moved($request);
        }
    }

    // Undecided, never accepted, because a budget that cannot be read may be the one that handed this head to the Maintainer.
    /**
     * @throws ReworkNotDecided
     */
    private function handedOverAtReviewBudget(ReworkRequest $request, OpenChange $change): bool
    {
        try {
            return $this->escalations->handedOverAtReviewBudget($request->project, $change->id->value, $change->head->hash);
        } catch (EscalationStillPending) {
            throw ReworkNotDecided::budgetUnread($request);
        }
    }

    /**
     * @throws ReworkNotDecided
     */
    private function refusedAtReviewBudget(ReworkRequest $request, OpenChange $change): ReworkDecision
    {
        $this->runs->recordRefused($request, $change, ReworkRefusal::ReviewBudgetReached);

        return ReworkDecision::reviewBudgetReached($change);
    }
}
