<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Plugin\Forge\Contract\AwaitedOwnerApproval;

interface LatestRoundStatus
{
    // Null for a change no round reviewed, because such a change was never under review and has no status to show.
    public function of(string $project, string $change): ?ReviewStatus;

    // Null unless the round is the change's latest stored round, because a view built from an older ledger snapshot must not show the status of a round it does not hold yet.
    public function ofRound(string $project, string $change, string $round): ?ReviewStatus;

    // The round and head whose findings only the owner settles while the change waits on the owner for them, and null otherwise, so the watcher asks the forge for the owner's approval of that round's head alone.
    public function ownerApprovalAwaited(string $project, string $change): ?AwaitedOwnerApproval;
}
