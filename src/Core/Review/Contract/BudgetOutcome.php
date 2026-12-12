<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// What the round budget decides for a rejected head at the budget (docs/design/05-architecture/07-reviews.md#review-convergence), recorded with the verdict step so every reader of the round takes the same route.
enum BudgetOutcome: string
{
    case Merge = 'merge';
    case HandOver = 'hand_over';
}
