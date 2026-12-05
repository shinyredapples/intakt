<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Plugin\Forge\Contract\CommitId;
use NoDiscard;

// Set only when the install has a container engine, so the reviewer runs in a review job against a clone of this exact head instead of in the app's own process.
final readonly class JobReview
{
    // The most a job gets, because sizing the limits for each review is plan task T60 (#1710).
    public const int LONGEST_SECONDS = 1800;

    public function __construct(
        public CommitId $head,
        // The panel reviewer's role name, so two reviewers of one head run as two jobs.
        public string $reviewer,
        // With the request, because only a request that runs in a job needs it, so no vendor is built with one.
        private JobReviewer $jobs,
        // Less than the most only when the reviewer's hold has less time left, so a verdict never comes in after the hold has ended.
        public int $seconds = self::LONGEST_SECONDS,
    ) {
    }

    public function within(int $seconds): self
    {
        return clone($this, ['seconds' => min(self::LONGEST_SECONDS, $seconds)]);
    }

    /**
     * @throws VerdictUnreadable
     */
    #[NoDiscard('a verdict that is not read approves nothing')]
    public function answerTo(ReviewRequest $request, ResolvedModel $model): JobVerdict
    {
        return $this->jobs->review($request, $this, $model);
    }
}
