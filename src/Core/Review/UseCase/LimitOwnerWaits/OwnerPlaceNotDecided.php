<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\LimitOwnerWaits;

use Intakt\Core\Review\Contract\HeldPushNotRecorded;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;

// Recoverable, because whoever holds the lock has decided within moments and the head must then still be tried; the delay is the retry strategy's.
final class OwnerPlaceNotDecided extends RecoverableMessageHandlingException
{
    public static function whileAnotherHeadIsDecided(): self
    {
        return new self('Another head is taking a place in the owner\'s queue.');
    }

    public static function changedMeanwhile(string $head): self
    {
        return new self(sprintf('The place of head %s in the owner\'s queue changed while the head was looked at.', $head));
    }

    public static function notRecorded(string $head, string $reason): self
    {
        return new self(sprintf('The place of head %s in the owner\'s queue could not be recorded: %s', $head, $reason));
    }

    public static function withoutTheWait(HeldPushNotRecorded $refused): self
    {
        return new self($refused->getMessage(), previous: $refused);
    }
}
