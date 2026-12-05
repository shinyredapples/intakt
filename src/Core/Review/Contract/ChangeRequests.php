<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Plugin\Forge\Contract\CommitId;

interface ChangeRequests
{
    // From the newest judged round of this exact head, as the loop's published verdict decides it, because a review of an older head says nothing about the current one.
    public function areAskedOn(string $project, string $change, CommitId $head): bool;
}
