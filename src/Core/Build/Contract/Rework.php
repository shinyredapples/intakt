<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

use Intakt\Core\Review\Contract\Finding;
use Intakt\Plugin\Forge\Contract\HeadReview;

final readonly class Rework
{
    /**
     * @param list<Finding>     $actList
     * @param list<FailedCheck> $failedChecks
     * @param list<HeadReview>  $otherReviews
     */
    public function __construct(
        public array $actList,
        public ?string $ciExcerpt,
        public string $publishedText,
        public array $failedChecks = [],
        public array $otherReviews = [],
        // The number of failed CI jobs the review lane sent this head back with, null when the lane did not send it back for red CI.
        public ?int $failedJobs = null,
    ) {
    }
}
