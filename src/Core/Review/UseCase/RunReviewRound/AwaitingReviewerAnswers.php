<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;

// Recoverable, so Messenger brings the message back whatever its retry limit, although each wait still raises the count in the RedeliveryStamp (see LockedBriefs); with a fixed delay, because nothing tells when another reviewer answers.
final class AwaitingReviewerAnswers extends RecoverableMessageHandlingException
{
    private const int LOOK_AGAIN_SECONDS = 30;

    public static function lookAgainLater(): self
    {
        return new self('The reviewer needs a substitute and waits for the answers of the round\'s other reviewers.', retryDelay: self::LOOK_AGAIN_SECONDS * 1000);
    }
}
