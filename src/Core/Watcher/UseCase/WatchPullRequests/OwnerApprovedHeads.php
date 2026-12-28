<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use DateTimeImmutable;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Review\Contract\PublicationHolds;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\NewestOwnerDecision;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OwnerApprovals;
use Intakt\Plugin\Forge\Contract\OwnerHeadDecision;
use Symfony\Component\Lock\LockInterface;

// Records the owner's newest decision on each open head, approval or send-back, whether or not a review ran there, because the owner may approve early and no review or CI round voids it. Once per decision, so what it settles is read from the ledger and not from the forge on every view.
final readonly class OwnerApprovedHeads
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

    // True only when no decision at the listed update time can be unread any more, because the caller marks the head read by it: not while one waits for a busy lock, and not for a read that began so soon after the update that a later decision can share its second.
    /**
     * @throws ChangeNotFound
     * @throws ForgeRateLimited
     * @throws ForgeReadFailed
     */
    public function recordFor(string $project, OpenChange $change): bool
    {
        if (!$this->reads->isDue($project, $change)) {
            return false;
        }

        $isQuiet = $this->reads->isQuiet($change);
        $newest = $this->approvals->newestDecisionOn($project, $change->id, $change->head);
        $isRecorded = $this->saysNothing($newest) || $this->recordUnderThePublicationLock($project, $change, $newest);

        if (!$isQuiet || !$isRecorded) {
            return false;
        }

        $this->reads->settled($project, $change);

        return true;
    }

    private function saysNothing(NewestOwnerDecision $newest): bool
    {
        return !$newest->decision instanceof OwnerHeadDecision && !$newest->approvalsVoidedUntil instanceof DateTimeImmutable;
    }

    // Under the lock a publication of the change holds through its record, and compared with the ledger there, because a pass that overlaps this one may have recorded this decision or a newer one since the forge read; false for a busy lock, which leaves the decision to the next pass.
    private function recordUnderThePublicationLock(string $project, OpenChange $change, NewestOwnerDecision $newest): bool
    {
        $lock = $this->holds->tryToHold($project, $change->id->value);

        if (!$lock instanceof LockInterface) {
            return false;
        }

        try {
            // The void first, because a decision older than the approval it voids counts again only without that approval.
            $this->recordVoid($project, $change, $newest->approvalsVoidedUntil);
            $this->recordDecision($project, $change, $newest->decision);

            return true;
        } finally {
            $lock->release();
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
            $this->ledger->ownerDecided($project, $change, new OwnerHeadDecision($decision->kind, $decision->decidedAt, $this->redactor->redact($decision->note)));
        }
    }

    private function listed(string $project, OpenChange $change): ListedHead
    {
        return new ListedHead($project, $change->id->value, $change->head->hash);
    }
}
