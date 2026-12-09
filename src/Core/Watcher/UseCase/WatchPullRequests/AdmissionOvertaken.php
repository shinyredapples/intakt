<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Lanes\Contract\AdmittedReviewHead;
use RuntimeException;

// Thrown inside the round start's transaction, so the round it queued is rolled back and discarded and the head waits for the lane's next admission.
final class AdmissionOvertaken extends RuntimeException
{
    public static function of(AdmittedReviewHead $admitted): self
    {
        return new self(sprintf('The review lane no longer holds the admission of head "%s" of change "%s".', $admitted->head->hash, $admitted->change->value));
    }
}
