<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Review\Contract\PublicationHolds;
use Intakt\Core\Watcher\Contract\ProtectedAsk;
use Intakt\Core\Watcher\Contract\ProtectedAskState;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Plugin\Forge\Contract\AwaitedOwnerApproval;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OwnerApprovals;
use Intakt\Plugin\Forge\Contract\ReviewToken;
use Symfony\Component\Lock\LockInterface;

// Records the owner's approval of the round whose owner findings are open at a pull request's head, or whose protected-head ask is, once per round, so what it settles is read from the ledger and not from the forge on every view.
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
        $failure = null;

        foreach ($this->awaitedRoundsOf($project, $change) as $round) {
            try {
                $this->recordIfApproved($project, $change, $round);
            } catch (ChangeNotFound|ForgeRateLimited|ForgeReadFailed $failed) {
                // Kept for after the other round, because a failed read of one round's approval must not hide the owner's approval of the other.
                $failure ??= $failed;
            }
        }

        if (null !== $failure) {
            throw $failure;
        }
    }

    // The round of the open owner findings and the round of the protected ask, which are two rounds when a later round of the head found owner-only findings, because the owner approves each verdict they were shown.
    /**
     * @return list<string>
     */
    private function awaitedRoundsOf(string $project, OpenChange $change): array
    {
        $ask = $this->heads->protectedAskAt($project, $change->id->value, $change->head->hash);
        $rounds = [
            $this->heads->ownerFindingsOpenAt($project, $change->id->value, $change->head->hash),
            $ask instanceof ProtectedAsk && ProtectedAskState::Open === $ask->state ? $ask->round : null,
        ];

        return array_values(array_unique(array_filter($rounds, static fn (?string $round): bool => null !== $round)));
    }

    /**
     * @throws ChangeNotFound
     * @throws ForgeRateLimited
     * @throws ForgeReadFailed
     */
    private function recordIfApproved(string $project, OpenChange $change, string $round): void
    {
        if ($this->approvals->approvesHead($project, $change->id, new AwaitedOwnerApproval($change->head, new ReviewToken($round)))) {
            $this->recordUnderThePublicationLock($project, $change, $round);
        }
    }

    // Under the lock a publication of the change holds through its record, and read again there, because a pass that overlaps this one may have recorded the same approval, and a publication may have replaced the round, since the forge read; a busy lock leaves the approval to the next pass, which reads it again.
    private function recordUnderThePublicationLock(string $project, OpenChange $change, string $round): void
    {
        $lock = $this->holds->tryToHold($project, $change->id->value);

        if (!$lock instanceof LockInterface) {
            return;
        }

        try {
            if (in_array($round, $this->awaitedRoundsOf($project, $change), true)) {
                $this->ledger->ownerApprovedHead($project, $change, $round);
            }
        } finally {
            $lock->release();
        }
    }
}
