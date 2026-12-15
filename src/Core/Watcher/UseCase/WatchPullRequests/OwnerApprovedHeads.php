<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Review\Contract\PublicationHolds;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Plugin\Forge\Contract\AwaitedOwnerApproval;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OwnerApprovals;
use Intakt\Plugin\Forge\Contract\ReviewToken;
use Symfony\Component\Lock\LockInterface;

// Records the owner's approval of the round whose owner findings are open at a pull request's head, once per round, so the findings it settles are read from the ledger and not from the forge on every view.
final readonly class OwnerApprovedHeads
{
    public function __construct(
        private WatchedHeads $heads,
        private OwnerApprovals $approvals,
        private PublicationHolds $holds,
        private WatcherLedger $ledger,
    ) {
    }

    /**
     * @throws ChangeNotFound
     * @throws ForgeRateLimited
     * @throws ForgeReadFailed
     */
    public function recordFor(string $project, OpenChange $change): void
    {
        $round = $this->awaitedRoundOf($project, $change);

        if (null === $round || !$this->approvals->approvesHead($project, $change->id, new AwaitedOwnerApproval($change->head, new ReviewToken($round)))) {
            return;
        }

        $this->recordUnderThePublicationLock($project, $change, $round);
    }

    private function awaitedRoundOf(string $project, OpenChange $change): ?string
    {
        return $this->heads->ownerFindingsOpenAt($project, $change->id->value, $change->head->hash);
    }

    // Under the lock a publication of the change holds through its record, and read again there, because a pass that overlaps this one may have recorded the same approval, and a publication may have replaced the round, since the forge read; a busy lock leaves the approval to the next pass, which reads it again.
    private function recordUnderThePublicationLock(string $project, OpenChange $change, string $round): void
    {
        $lock = $this->holds->tryToHold($project, $change->id->value);

        if (!$lock instanceof LockInterface) {
            return;
        }

        try {
            if ($round === $this->awaitedRoundOf($project, $change)) {
                $this->ledger->ownerApprovedHead($project, $change, $round);
            }
        } finally {
            $lock->release();
        }
    }
}
