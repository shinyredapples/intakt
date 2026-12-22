<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Closure;
use Doctrine\DBAL\Exception\RetryableException;
use RuntimeException;

// Neither recoverable nor unrecoverable by itself, because RetryLockedBrief decides from its own count whether the reviewer runs again.
final class BriefLocked extends RuntimeException
{
    /**
     * @param Closure(): void $handBack
     */
    public static function afterHandingBack(Closure $handBack, RetryableException $lock): self
    {
        try {
            $handBack();
        } catch (RetryableException) {
            // Ignored, because the message goes back either way: a reviewer still running then waits for its hold to end.
        }

        return new self('Another writer held the database while the reviewer\'s brief was built; the reviewer starts again later.', previous: $lock);
    }
}
