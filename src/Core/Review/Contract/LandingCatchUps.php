<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Merge\Contract\ChangeLanded;

interface LandingCatchUps
{
    // Called in the transaction that records the landing, under the project's landing lock, so a crash neither loses nor doubles a catch-up.
    /**
     * @throws CatchUpNotRecorded
     */
    public function recordDue(ChangeLanded $landed, BranchMerge $landing): void;
}
