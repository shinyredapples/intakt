<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\HandBudgetHeadToLanding;

use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Throwable;

// Forced, because Messenger's own count may already be used up by the waits; RetryFailedHandOff bounds it instead. It carries the count too, because the exception is all that a parallel worker process hands back of what its bus added (KeepFailedHandOffsForRetry).
final class HandOffRetried extends RecoverableMessageHandlingException
{
    private function __construct(public readonly FailedHandOffs $failures, Throwable $failure, int $milliseconds)
    {
        parent::__construct(
            sprintf('The hand-over to landing failed and is tried again: %s', $failure->getMessage()),
            previous: $failure,
            retryDelay: $milliseconds,
            forceRetry: true,
        );
    }

    public static function after(Throwable $failure, FailedHandOffs $failures, int $milliseconds): self
    {
        return new self($failures, $failure, $milliseconds);
    }
}
