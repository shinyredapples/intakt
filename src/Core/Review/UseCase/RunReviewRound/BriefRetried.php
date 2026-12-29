<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;

// Forced, so the forced retries before it (a held or rate-limited reviewer) do not use up the briefs; RetryLockedBrief bounds it by its own count instead. It carries that count too, because the exception is all that a parallel worker process hands back of what its bus added (KeepLockedBriefsForRetry).
final class BriefRetried extends RecoverableMessageHandlingException
{
    private function __construct(public readonly LockedBriefs $locked, int $milliseconds)
    {
        parent::__construct(
            'Another writer held the database before the reviewer\'s model was asked; the reviewer starts again.',
            retryDelay: $milliseconds,
            forceRetry: true,
        );
    }

    public static function in(int $milliseconds, LockedBriefs $locked): self
    {
        return new self($locked, $milliseconds);
    }
}
