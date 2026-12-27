<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Merge\Contract\ChangeLanded;

interface LandedBudgetMerges
{
    // Only completed landings, because a head the round budget merged is listed once it reached main.
    /**
     * @return list<ChangeLanded>
     */
    public function newestFirst(): array;
}
