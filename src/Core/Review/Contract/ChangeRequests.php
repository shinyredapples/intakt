<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Plugin\Forge\Contract\CommitId;

interface ChangeRequests
{
    // From the newest judged round of this exact head, as the loop's published verdict decides it, because a review of an older head says nothing about the current one.
    public function areAskedOn(string $project, string $change, CommitId $head): bool;

    // Every judged, published round of the change in this project, on any head, that asked for changes with a comment, because each such send-back is one completed review cycle; an open, unpublished, approving or withdrawing round is none. The lane's red-CI send-backs of the change count too, the third in a row as one cycle (docs/plan.md, T57).
    public function completedCycles(string $project, string $change): int;

    // Only the judged, published rounds that asked for changes with a comment, without red-CI send-backs, because a send-back records this number to place itself among them.
    public function publishedRequests(string $project, string $change): int;
}
