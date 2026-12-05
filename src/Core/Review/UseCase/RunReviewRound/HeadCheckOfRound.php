<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\HandBack\Contract\CheckResults;
use Intakt\Core\HandBack\Contract\HeadCheckResult;
use Intakt\Core\Review\Contract\RecordedIdentityMalformed;
use Intakt\Core\Review\Domain\ReviewRound;

// The check result of the round's head for the reviewer brief, kept out of the handler so the handler stays within its complexity limit.
final readonly class HeadCheckOfRound
{
    public function __construct(
        private CheckResults $checks,
    ) {
    }

    // None for a round stored before identities were recorded, because its head is not known and a missing result never holds up a review.
    public function of(ReviewRound $round): ?HeadCheckResult
    {
        try {
            return $this->checks->ofHead($round->identity()->commits->head->hash);
        } catch (RecordedIdentityMalformed) {
            return null;
        }
    }
}
