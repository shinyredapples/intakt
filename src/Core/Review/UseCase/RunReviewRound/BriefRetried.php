<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;

// Forced, so the forced retries before it (a held or rate-limited reviewer) do not use up the briefs; RetryLockedBrief bounds it by its own count instead.
final class BriefRetried extends RecoverableMessageHandlingException
{
    public static function in(int $milliseconds): self
    {
        return new self(
            'Another writer held the database while the reviewer\'s brief was built; the reviewer starts again.',
            retryDelay: $milliseconds,
            forceRetry: true,
        );
    }
}
