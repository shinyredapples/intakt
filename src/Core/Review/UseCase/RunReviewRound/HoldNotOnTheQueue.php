<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;

// The recovery stops instead of giving the delivery back alone, because a reviewer message without its ended hold would wait out the hold anyway, and a hold ended on another connection would not roll back with its delivery.
final class HoldNotOnTheQueue extends RuntimeException implements ReportableFailure
{
    public static function of(string $reviewerId): self
    {
        return new self(sprintf('The hold of reviewer %s is not stored on the async queue\'s database connection, so its delivery was not given back.', $reviewerId));
    }
}
