<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Review\Contract\PublicationHolds;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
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

        $decision = $this->approvals->newestDecisionOn($project, $change->id, $change->head);

        if (!$decision instanceof OwnerHeadDecision || $this->recordUnderThePublicationLock($project, $change, $decision)) {
            $this->reads->settled($project, $change);
        }
    }

    // Under the lock a publication of the change holds through its record, and compared with the ledger there, because a pass that overlaps this one may have recorded this decision or a newer one since the forge read; false for a busy lock, which leaves the decision to the next pass.
    private function recordUnderThePublicationLock(string $project, OpenChange $change, OwnerHeadDecision $decision): bool
    {
        $lock = $this->holds->tryToHold($project, $change->id->value);

        if (!$lock instanceof LockInterface) {
            return false;
        }

        try {
            $recorded = $this->heads->ownerDecisionOn(new ListedHead($project, $change->id->value, $change->head->hash));

            if (!$recorded instanceof OwnerHeadDecision || $decision->overrides($recorded)) {
                // Redacted before it is stored, because the ledger is never rewritten and the note is whatever the owner pasted.
                $this->ledger->ownerDecided($project, $change, new OwnerHeadDecision($decision->kind, $decision->decidedAt, $this->redactor->redact($decision->note)));
            }

            return true;
        } finally {
            $lock->release();
        }
    }
}
