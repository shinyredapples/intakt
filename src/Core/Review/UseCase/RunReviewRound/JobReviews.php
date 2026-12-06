<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Job\Contract\ContainerEngine;
use Intakt\Core\Review\Contract\JobReview;
use Intakt\Core\Review\Contract\JobReviewer;
use Intakt\Plugin\Forge\Contract\CommitId;

// Decided per review from the install's setting, so an install without a container engine keeps reviewing in its own process.
final readonly class JobReviews
{
    public function __construct(
        private ContainerEngine $engine,
        private JobReviewer $jobs,
    ) {
    }

    public function of(CommitId $head, string $role): ?JobReview
    {
        return $this->engine->isConfigured() ? new JobReview($head, $role, $this->jobs) : null;
    }
}
