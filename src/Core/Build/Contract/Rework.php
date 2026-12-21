<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\RedCiCause;
use Intakt\Plugin\Forge\Contract\HeadReview;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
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
        public RedCiCause $redCiCause = RedCiCause::CiFailed,
        // Only once a move of main released a hold of this head, because the held head can only change through a build that merges main first.
        public bool $mergeMain = false,
    ) {
    }
}
