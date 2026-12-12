<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\LatestRoundStatus;
use Intakt\Core\Review\Contract\ReviewStatus;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\UseCase\PublishVerdict\OwnerAsks;
use Intakt\Core\Review\UseCase\PublishVerdict\VerdictForTheLoop;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Plugin\Forge\Contract\HeadStatus;

// From the status the forge took, because until then the people on the pull request cannot see the verdict, and after it an approval waits for CI or the merge while a request for changes waits for the builder.
final readonly class StoredLatestRoundStatus implements LatestRoundStatus
{
    public function __construct(
        private ReviewRounds $rounds,
        private VerdictForTheLoop $verdicts,
        private OwnerAsks $ownerAsks,
    ) {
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

        $published = $latest['published'] ?? (null === $latest['publishedAt'] ? null : $this->publishedBeforeItsStatusWasKept($project, $change));

        return match ($published) {
            HeadStatus::Success => ReviewStatus::Approved,
            HeadStatus::Failure => ReviewStatus::WithBuilder,
            // Waiting on you, because only an owner ask publishes pending: an approved protected head that needs the owner's approval (docs/architecture/handed-to-intakt.md).
            HeadStatus::Pending => ReviewStatus::WaitingOnYou,
            HeadStatus::Error, null => ReviewStatus::InReview,
        };
    }

    // Decided again as the publication decided it, because a round published before migration Version20261212100000 kept only the time; the whole round is loaded only for such a round, so every other card keeps the narrow read.
    private function publishedBeforeItsStatusWasKept(string $project, string $change): ?HeadStatus
    {
        $round = array_first($this->rounds->ofEverySpelling($project, $change));

        if (null === $round) {
            return null;
        }

        $status = $this->verdicts->of($round)->status;

        return HeadStatus::Success === $status && $this->ownerAsks->wasAskedOn($round, $round->identity()->commits->head->hash) ? HeadStatus::Pending : $status;
    }
}
