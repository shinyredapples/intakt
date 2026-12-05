<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Plugin\Forge\Contract\CommitId;
use NoDiscard;

// Set only when the install has a container engine, so the reviewer runs in a review job against a clone of this exact head instead of in the app's own process.
final readonly class JobReview
{
    // A job's time limit, here so the vendor can tell whether another job still ends inside the reviewer's ceiling.
    public const int LONGEST_SECONDS = 1800;

    public function __construct(
        public CommitId $head,
        // The panel reviewer's role name, so two reviewers of one head run as two jobs.
        public string $reviewer,
        // With the request, because only a request that runs in a job needs it, so no vendor is built with one.
        private JobReviewer $jobs,
    ) {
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
