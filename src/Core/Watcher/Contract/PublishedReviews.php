<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

use Intakt\Core\ReviewerForLoop\Contract\ProjectMode;
use Intakt\Core\ReviewerForLoop\Contract\ProjectModes;

// The one rule for every intakt/review status, Review's verdicts and the watcher's cancelled status alike, so the loop gets a status on exactly the pull requests it gets a review on. In any mode for a pull request handed to Intakt, because the loop leaves it and Intakt's review is the one that counts there, while the loop's own heads of a live project stay with the weekly report.
final readonly class PublishedReviews
{
    public function __construct(
        private ProjectModes $modes,
        private HandedOverChanges $handed,
    ) {
    }

    public function arePublishedFor(string $project, string $change): bool
    {
        return ProjectMode::ReviewerForLoop === $this->modes->of($project) || $this->handed->isHandedToIntakt($project, $change);
    }
}
