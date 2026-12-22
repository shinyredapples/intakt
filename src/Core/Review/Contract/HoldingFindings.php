<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Plugin\Forge\Contract\CommitId;

interface HoldingFindings
{
    // The most severe open finding that keeps this exact head from merging, the builder's to fix or the owner's to settle. Null while a review of the pull request still runs, because its verdict may close that finding, and while CI is red on the head, because that failure comes first.
    public function mostSevereAt(string $project, string $change, CommitId $head): ?Finding;
}
