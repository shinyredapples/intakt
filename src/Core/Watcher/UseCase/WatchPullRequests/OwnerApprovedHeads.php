<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use DateTimeImmutable;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Review\Contract\PublicationHolds;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Contract\OwnerAnswers;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\NewestOwnerDecision;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OwnerApprovals;
use Intakt\Plugin\Forge\Contract\OwnerHeadDecision;
use Symfony\Component\Lock\LockInterface;

// Records the owner's newest decision on each open head, approval or send-back, whether or not a review ran there, because the owner may approve early and no review or CI round voids it. Once per decision, so what it settles is read from the ledger and not from the forge on every view.
final readonly class OwnerApprovedHeads implements OwnerAnswers
{
    public function __construct(
        private WatchedHeads $heads,
        private OwnerApprovals $approvals,
        private PublicationHolds $holds,
        private WatcherLedger $ledger,
        private Redactor $redactor,
        private OwnerDecisionReads $reads,
    ) {
    }

    // Settled only when no decision at the listed update time can be unread any more: not while one waits for a busy lock, and not for a read that began so soon after the update that a later decision can share its second.
    /**
     * @throws ChangeNotFound
     * @throws ForgeRateLimited
     * @throws ForgeReadFailed
     */
    public function recordFor(string $project, OpenChange $change): void
    {
        if (!$this->reads->isDue($project, $change)) {
            return;
        }

        $isQuiet = $this->reads->isQuiet($change);
        $newest = $this->approvals->newestDecisionOn($project, $change->id, $change->head);

        if ($this->recordUnderThePublicationLock($project, $change, [$change->head->hash => $newest]) && $isQuiet) {
            $this->reads->settled($project, $change);
        }
    }

    // Each answer on the head it was given on, because heads that show the same decision share it from there. True once, when neither the listed head nor an earlier one can hold an unread answer any more, because the caller marks the pull request read by it.
    /**
     * @throws ChangeNotFound
     * @throws ForgeRateLimited
     * @throws ForgeReadFailed
     */
    public function recordEarlierFor(string $project, OpenChange $change): bool
    {
        $earlier = $this->heads->otherHeadsSharingItsDecisions(new ListedHead($project, $change->id->value, $change->head->hash));

        if (null === $earlier || !$this->reads->isDue($project, $change, $earlier)) {
            return false;
        }

        $isQuiet = $this->reads->isQuiet($change);
        $isRecorded = $this->recordUnderThePublicationLock($project, $change, $this->answersOn($project, $change, $earlier));

        if (!$isQuiet || !$isRecorded || $this->reads->isDue($project, $change)) {
            return false;
        }

        $this->reads->settled($project, $change, $earlier);

        return true;
    }

    // Held from choosing the heads to the decision, because every line it is made from is written under this lock: one written in between could count an approval on a head the forge was not asked about. Past the read marks, because they tell when a pass last looked and the caller needs what the owner says now. The head itself is compared with its record as the others are, because an approval deleted there must not let it through either.
    public function isDependencyChangeApprovedNow(string $project, OpenChange $change): ?bool
    {
        $lock = $this->holds->tryToHold($project, $change->id->value);

        if (!$lock instanceof LockInterface) {
            return null;
        }

        try {
            $listed = $this->listed($project, $change);
            $this->record($project, $change, $this->answersOn($project, $change, [$listed, ...$this->heads->otherHeadsSharingItsDecisions($listed) ?? []]));

            return $this->heads->isDependencyChangeApproved($listed);
        } finally {
            $lock->release();
        }
    }

    /**
     * @param list<ListedHead> $earlier
     *
     * @return array<string, NewestOwnerDecision>
     *
     * @throws ChangeNotFound
     * @throws ForgeRateLimited
     * @throws ForgeReadFailed
     */
    private function answersOn(string $project, OpenChange $change, array $earlier): array
    {
        if ([] === $earlier) {
            return [];
        }

        // Before the forge is asked, because an approval another pass records meanwhile can be missing from the answer and still stand.
        $recorded = array_combine(array_column($earlier, 'head'), array_map($this->heads->ownerDecisionOn(...), $earlier));
        $answers = $this->approvals->newestDecisionsOnEarlier($project, $change->id, array_map(static fn (ListedHead $head): CommitId => new CommitId($head->head), $earlier));

        foreach ($answers as $head => $answer) {
            $answers[$head] = $answer->comparedWith($recorded[$head] ?? null);
        }

        return $answers;
    }

    // Under the lock a publication of the change holds through its record, and compared with the ledger there, because a pass that overlaps this one may have recorded this decision or a newer one since the forge read; false for a busy lock, which leaves the decisions to the next pass.
    /**
     * @param array<string, NewestOwnerDecision> $answers
     */
    private function recordUnderThePublicationLock(string $project, OpenChange $change, array $answers): bool
    {
        if (!array_any($answers, static fn (NewestOwnerDecision $newest): bool => $newest->decision instanceof OwnerHeadDecision || $newest->approvalsVoidedUntil instanceof DateTimeImmutable)) {
            return true;
        }

        $lock = $this->holds->tryToHold($project, $change->id->value);

        if (!$lock instanceof LockInterface) {
            return false;
        }

        try {
            $this->record($project, $change, $answers);

            return true;
        } finally {
            $lock->release();
        }
    }

    private function listed(string $project, OpenChange $change): ListedHead
    {
        return new ListedHead($project, $change->id->value, $change->head->hash);
    }

    /**
     * @param array<string, NewestOwnerDecision> $answers
     */
    private function record(string $project, OpenChange $change, array $answers): void
    {
        foreach ($answers as $head => $newest) {
            $answered = new OpenChange($change->id, new CommitId($head), $change->updatedAt);
            // The void first, because a decision older than the approval it voids counts again only without that approval.
            $this->recordVoid($project, $answered, $newest->approvalsVoidedUntil);
            $this->recordDecision($project, $answered, $newest->decision);
        }
    }

    // Also when no approval is recorded, because an overlapping pass that read one before the forge voided it may still wait to record it.
    private function recordVoid(string $project, OpenChange $change, ?DateTimeImmutable $until): void
    {
        $recorded = $this->heads->ownerApprovalsVoidedUntil($this->listed($project, $change));

        if ($until instanceof DateTimeImmutable && (!$recorded instanceof DateTimeImmutable || $until > $recorded)) {
            $this->ledger->ownerApprovalsVoided($project, $change, $until);
        }
    }

    private function recordDecision(string $project, OpenChange $change, ?OwnerHeadDecision $decision): void
    {
        $listed = $this->listed($project, $change);

        if (!$decision instanceof OwnerHeadDecision || $decision->isVoidedBy($this->heads->ownerApprovalsVoidedUntil($listed))) {
            return;
        }

        $recorded = $this->heads->ownerDecisionOn($listed);

        if (!$recorded instanceof OwnerHeadDecision || $decision->overrides($recorded)) {
            // Redacted before it is stored, because the ledger is never rewritten and the note is whatever the owner pasted.
            $this->ledger->ownerDecided($project, $change, new OwnerHeadDecision($decision->kind, $decision->decidedAt, $this->redactor->redact($decision->note), $decision->review));
        }
    }
}
