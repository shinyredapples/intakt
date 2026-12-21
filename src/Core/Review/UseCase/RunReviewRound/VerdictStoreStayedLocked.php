<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

// Unrecoverable once the queue's retries are used up, so the failed message's listener blocks the reviewer with this reason instead of the lock wait going on for good.
final class VerdictStoreStayedLocked extends UnrecoverableMessageHandlingException
{
    public const string REASON = 'the reviewer\'s verdict was not stored, because the database stayed locked through every retry';

    public static function after(int $stores): self
    {
        return new self(sprintf('The reviewer\'s verdict was not stored in %d attempts, because the database stayed locked.', $stores));
    }
}
