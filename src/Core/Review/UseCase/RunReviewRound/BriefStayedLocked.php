<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

// Unrecoverable once the queue's retries are used up, so the failed message's listener ends the reviewer with this reason instead of the round waiting for good.
final class BriefStayedLocked extends UnrecoverableMessageHandlingException
{
    public const string REASON = 'the reviewer was not asked, because the database stayed locked through every retry of building its brief';

    public static function after(int $briefs): self
    {
        return new self(sprintf('The reviewer\'s brief was not built in %d attempts, because the database stayed locked.', $briefs));
    }
}
