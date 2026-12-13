<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Review\Contract\LatestRoundStatus;
use Intakt\Plugin\Forge\Contract\AwaitedOwnerApproval;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OwnerApprovals;
use Symfony\Component\Lock\LockFactory;

// Recorded by the watcher, because the label and the board read the status from the stored round and the watcher's lines, never from the forge, so both move on together once the owner settled the findings on that same head.
final readonly class OwnerApprovedHeads
{
    public function __construct(
        private LatestRoundStatus $statuses,
        private WatcherLedger $ledger,
        private LockFactory $locks,
        private OwnerApprovals $approvals,
    ) {
    }

    // Only for the head the pull request is listed at, because an approval of a head pushed over settles nothing; once recorded, the change no longer waits on the owner, so the line is written once.
    /**
     * @throws ChangeNotFound
     * @throws ForgeRateLimited
     * @throws ForgeReadFailed
     */
    public function recordFor(string $project, OpenChange $change): void
    {
        $awaited = $this->awaitedAt($project, $change);
        if (!$awaited instanceof AwaitedOwnerApproval || !$this->approvals->approvesHead($project, $change->id, $awaited)) {
            return;
        }

        $this->recordOnce($project, $change, $awaited);
    }

    private function awaitedAt(string $project, OpenChange $change): ?AwaitedOwnerApproval
    {
        $awaited = $this->statuses->ownerApprovalAwaited($project, $change->id->value);

        return $awaited instanceof AwaitedOwnerApproval && $awaited->head->equals($change->head) ? $awaited : null;
    }

    // Under a lock per pull request, with the wait read again inside it, because two overlapping passes can both read the same approval, and only the first may write its line. Tried without waiting, because a pass has a time budget and the pass holding the lock writes the same line.
    private function recordOnce(string $project, OpenChange $change, AwaitedOwnerApproval $read): void
    {
        $lock = $this->locks->createLock('watcher-owner-approval-'.hash('sha256', json_encode([$project, $change->id->value], JSON_THROW_ON_ERROR)));
        if (!$lock->acquire(false)) {
            return;
        }

        try {
            $still = $this->awaitedAt($project, $change);
            if ($still instanceof AwaitedOwnerApproval && $still->round->value === $read->round->value) {
                $this->ledger->ownerApprovedHead($project, $change, $read->round->value);
            }
        } finally {
            $lock->release();
        }
    }
}
