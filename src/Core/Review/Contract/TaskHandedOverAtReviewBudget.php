<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;

// Thrown instead of an outcome, because a chosen tier would start the build the hand-over stops: docs/design/05-architecture/07-reviews.md#review-convergence
final class TaskHandedOverAtReviewBudget extends RuntimeException implements ReportableFailure
{
    public static function of(string $change): self
    {
        return new self(sprintf('The change ("%s") used its reviewed heads with a tagged P1 its reviewer demonstrated still open, so the task is handed over to the Maintainer and no build starts.', $change));
    }
}
