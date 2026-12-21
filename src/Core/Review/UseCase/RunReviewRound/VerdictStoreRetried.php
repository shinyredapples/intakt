<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;

// Forced, so the forced retries before it (a held or rate-limited reviewer) do not use up the stores; RetryVerdictStore bounds it by its own count instead.
final class VerdictStoreRetried extends RecoverableMessageHandlingException
{
    public static function in(int $milliseconds): self
    {
        return new self(
            'Another writer held the database while the reviewer\'s verdict was stored; the verdict is stored again.',
            retryDelay: $milliseconds,
            forceRetry: true,
        );
    }
}
