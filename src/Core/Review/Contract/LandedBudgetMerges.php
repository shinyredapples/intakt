<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Merge\Contract\ChangeLanded;

interface LandedBudgetMerges
{
    // Completed landings, because the budget's decision alone does not say that the head reached main: landing can still refuse it, and a newer head can replace it.
    /**
     * @return list<ChangeLanded>
     */
    public function newestFirst(): array;
}
