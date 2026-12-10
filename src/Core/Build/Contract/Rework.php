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
        // Null when the review lane did not send this head back for red CI, because only that send-back carries a failed-job count (docs/plan.md, T57).
        public ?int $failedJobs = null,
        // True when that send-back was for a cancelled run nothing replaced, so the builder looks for a timeout or a stopped run instead of a failed test.
        public bool $ciCancelled = false,
    ) {
    }
}
