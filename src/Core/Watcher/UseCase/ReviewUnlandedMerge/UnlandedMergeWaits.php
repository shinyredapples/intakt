<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\ReviewUnlandedMerge;

use Intakt\Core\Watcher\Contract\ListingInProgress;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;

// Retried until the listing ends, because giving up would leave the merge without a review.
final class UnlandedMergeWaits extends RecoverableMessageHandlingException
{
    private const int RETRY_AFTER_MILLISECONDS = 5_000;

    public static function forTheListing(ListingInProgress $running): self
    {
        return new self($running->getMessage(), 0, $running, self::RETRY_AFTER_MILLISECONDS);
    }
}
