<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;

// Forced, so the forced retries before it (a held or rate-limited reviewer) do not use up the stores; RetryVerdictStore bounds it by its own count instead. It carries the answer too, because the exception is all that a parallel worker process hands back of what its bus added (KeepPendingVerdictForRetry).
final class VerdictStoreRetried extends RecoverableMessageHandlingException
{
    private function __construct(public readonly PendingVerdict $pending, int $milliseconds)
    {
        parent::__construct(
            'Another writer held the database while the reviewer\'s result was stored; the result is stored again.',
            retryDelay: $milliseconds,
            forceRetry: true,
        );
    }

    public static function in(int $milliseconds, PendingVerdict $pending): self
    {
        return new self($pending, $milliseconds);
    }
}
