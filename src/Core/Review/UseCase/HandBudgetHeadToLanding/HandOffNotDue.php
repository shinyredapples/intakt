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
        return new self(sprintf('The watcher has not listed %s since a minute after its verdict was published, so landing would take the verdict for an edit.', $change), retryDelay: self::RETRY_AFTER_MILLISECONDS);
    }

    public static function whileUnread(string $change): self
    {
        return new self(sprintf('The owner\'s decision on %s was not read two minutes after the pull request last changed, so landing does not get the head.', $change), retryDelay: self::RETRY_AFTER_MILLISECONDS);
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
