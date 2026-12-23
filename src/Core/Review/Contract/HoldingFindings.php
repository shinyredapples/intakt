<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Plugin\Forge\Contract\CommitId;

interface HoldingFindings
{
    // True until the newest round's verdict is on the pull request and while the strong tier looks at a P1 again, because either can still change what holds the head; a round past its wait ceiling no longer counts.
    public function isUnderReview(string $project, string $change): bool;

    // The most severe open finding that keeps this exact head from merging, the builder's to fix or the owner's to settle. Null while a review of the pull request still runs, because its verdict may close that finding, and while CI is red on the head, because that failure comes first.
    public function mostSevereAt(string $project, string $change, CommitId $head): ?Finding;

    // True when the newest review published on this exact head did not approve it, when none was published, and while a protected head still waits for the owner's approval. False while a review of the pull request still runs, because its verdict may be the approval.
    public function lacksApprovalAt(string $project, string $change, CommitId $head): bool;
}
