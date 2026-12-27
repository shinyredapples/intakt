<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\HandBudgetHeadToLanding;

use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Throwable;

// Recoverable, because the hand-off waits for other messages of the round and must not end in the failure transport for it.
final class HandOffNotDue extends RecoverableMessageHandlingException
{
    private const int RETRY_AFTER_MILLISECONDS = 60_000;

    public static function whilePublishing(string $change): self
    {
        return new self(sprintf('The verdict of %s was not published a minute ago yet, so landing would take its comment for an edit.', $change), retryDelay: self::RETRY_AFTER_MILLISECONDS);
    }

    public static function whileEscalating(string $change, Throwable $pending): self
    {
        return new self(
            sprintf('An escalation of %s has no outcome yet, so landing does not get the head.', $change),
            previous: $pending,
            retryDelay: self::RETRY_AFTER_MILLISECONDS,
        );
    }
}
