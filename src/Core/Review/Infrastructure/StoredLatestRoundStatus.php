<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\LatestRoundStatus;
use Intakt\Core\Review\Contract\ReviewStatus;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Plugin\Forge\Contract\HeadStatus;

// From the status the forge took, because until then the people on the pull request cannot see the verdict, and after it an approval waits for CI or the merge while a request for changes waits for the builder.
final readonly class StoredLatestRoundStatus implements LatestRoundStatus
{
    public function __construct(private ReviewRounds $rounds)
    {
    }

    public function of(string $project, string $change): ?ReviewStatus
    {
        $latest = $this->rounds->latestPublicationOf($project, $change);

        if (null === $latest) {
            return null;
        }

        if (RoundState::Judged !== $latest['state']) {
            return ReviewStatus::InReview;
        }

        return match ($latest['published']) {
            HeadStatus::Success => ReviewStatus::Approved,
            HeadStatus::Failure => ReviewStatus::WithBuilder,
            // Waiting on you, because only an owner ask publishes pending: an approved protected head that needs the owner's approval (docs/architecture/handed-to-intakt.md).
            HeadStatus::Pending => ReviewStatus::WaitingOnYou,
            // In review, because a round published before the forge's status was kept cannot tell an approval from a request for changes until its next publication.
            HeadStatus::Error, null => ReviewStatus::InReview,
        };
    }
}
