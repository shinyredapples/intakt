<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Review\Contract\LatestRoundStatus;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OwnerApprovals;

// Recorded by the watcher, because the label and the board read the status from the stored round and the watcher's lines, never from the forge, so both move on together once the owner settled the findings on that same head.
final readonly class OwnerApprovedHeads
{
    public function __construct(
        private LatestRoundStatus $statuses,
        private WatcherLedger $ledger,
        private ?OwnerApprovals $approvals = null,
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
        if (!$this->approvals instanceof OwnerApprovals) {
            return;
        }

        $awaiting = $this->statuses->headAwaitingOwner($project, $change->id->value);
        if (!$awaiting instanceof CommitId || 0 !== strcasecmp($awaiting->hash, $change->head->hash)) {
            return;
        }

        if ($this->approvals->approvesHead($project, $change->id, $awaiting)) {
            $this->ledger->ownerApprovedHead($project, $change);
        }
    }
}
