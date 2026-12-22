<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Doctrine\DBAL\Exception\RetryableException;
use RuntimeException;

// Neither recoverable nor unrecoverable by itself, because RetryLockedBrief decides from its own count whether the reviewer runs again.
final class BriefLocked extends RuntimeException
{
    public static function by(RetryableException $lock): self
    {
        return new self('Another writer held the database while the reviewer\'s brief was built; the reviewer starts again later.', previous: $lock);
    }
}
