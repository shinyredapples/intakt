<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Closure;
use Doctrine\DBAL\Exception\RetryableException;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Plugin\Vendor\Contract\LockedBeforeTheCall;
use RuntimeException;

// A lock before the model is asked, while the brief is built or inside the vendor's review; neither recoverable nor unrecoverable by itself, because RetryLockedBrief decides from its own count whether the reviewer runs again; names the attempt by its conversation, because once handed back another delivery can start a new one that this lock must not end.
final class BriefLocked extends RuntimeException
{
    private function __construct(public readonly string $conversationId, RetryableException|LockedBeforeTheCall $lock)
    {
        parent::__construct('Another writer held the database before the reviewer\'s model was asked; the reviewer starts again later.', previous: $lock);
    }

    /**
     * @param Closure(RoundReviewer): void $handBack
     */
    public static function afterHandingBack(RoundReviewer $attempt, Closure $handBack, RetryableException|LockedBeforeTheCall $lock): self
    {
        try {
            $handBack($attempt);
        } catch (RetryableException) {
            // Ignored, because the message goes back either way: a reviewer still running then waits for its hold to end.
        }

        return new self($attempt->conversationId()->toRfc4122(), $lock);
    }
}
