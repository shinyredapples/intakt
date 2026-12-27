<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Closure;
use Doctrine\DBAL\Exception\RetryableException;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Plugin\Vendor\Contract\LockedBeforeTheCall;
use RuntimeException;

// A lock before the model is asked, while the reviewer is taken, its brief is built or inside the vendor's review; neither recoverable nor unrecoverable by itself, because RetryLockedBrief decides from its own count whether the reviewer runs again; names a started attempt by its conversation, because once handed back another delivery can start a new one that this lock must not end.
final class BriefLocked extends RuntimeException
{
    private function __construct(public readonly ?string $conversationId, ReviewEventNotRecorded|RetryableException|LockedBeforeTheCall $lock)
    {
        parent::__construct('Another writer held the database before the reviewer\'s model was asked; the reviewer starts again later.', previous: $lock);
    }

    // Without an attempt to name or hand back, because the lock rolled the take back; counted here, because Messenger's own count also holds every wait for the other reviewers. A refusal that is no lock passes unchanged.
    /**
     * @param Closure(): RoundReviewer $take
     *
     * @throws self
     */
    public static function raisedByTaking(Closure $take): RoundReviewer
    {
        try {
            return $take();
        } catch (ReviewEventNotRecorded|RetryableException $refused) {
            throw $refused instanceof ReviewEventNotRecorded && !$refused->wasLockedOut() ? $refused : new self(null, $refused);
        }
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
