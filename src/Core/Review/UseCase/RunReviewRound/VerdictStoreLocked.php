<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Doctrine\DBAL\Exception\RetryableException;
use RuntimeException;

// Carries the answer out of the rolled-back store, so RetryVerdictStore can send it back to the queue with the message; neither recoverable nor unrecoverable by itself, because that middleware decides from its own count.
final class VerdictStoreLocked extends RuntimeException
{
    private function __construct(public readonly PendingVerdict $pending, ReviewEventNotRecorded|RetryableException $locked)
    {
        parent::__construct('Another writer held the database while the reviewer\'s verdict was stored; the verdict is stored again later.', previous: $locked);
    }

    // The refusal itself when it is no lock, so the caller's local retries still take it.
    public static function unlessRefused(PendingVerdict $pending, ReviewEventNotRecorded|RetryableException $refused): self|ReviewEventNotRecorded
    {
        return $refused instanceof ReviewEventNotRecorded && !$refused->wasLockedOut() ? $refused : new self($pending, $refused);
    }
}
