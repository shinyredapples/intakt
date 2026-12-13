<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Review\Contract\LatestRoundStatus;
use Intakt\Core\Review\Contract\ReviewStatus;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Symfony\Component\Uid\TimeBasedUidInterface;
use Symfony\Component\Uid\Uuid;

// From the status the forge took, because until then the people on the pull request cannot see the verdict, and after it an approval waits for CI or the merge while a request for changes waits for the builder.
final readonly class StoredLatestRoundStatus implements LatestRoundStatus
{
    public function __construct(
        private ReviewRounds $rounds,
        private WatchedHeads $heads,
    ) {
    }

    public function of(string $project, string $change): ?ReviewStatus
    {
        $latest = $this->rounds->latestPublicationOf($project, $change);

        return null === $latest ? null : $this->statusOf($project, $change, $latest);
    }

    public function ofRound(string $project, string $change, string $round): ?ReviewStatus
    {
        $latest = $this->rounds->latestPublicationOf($project, $change);

        if (null === $latest || !Uuid::isValid($round) || !$latest['id']->equals(Uuid::fromString($round))) {
            return null;
        }

        return $this->statusOf($project, $change, $latest);
    }

    // A judged round without a status the forge took with its latest publication (not published yet, published before migration Version20261212110000, or published again by the release before after a rollback) is in review, so the judge's call places it on the board until its next publication keeps the status.
    /**
     * @param array{id: Uuid, state: RoundState, published: ?HeadStatus} $latest
     */
    private function statusOf(string $project, string $change, array $latest): ReviewStatus
    {
        if (RoundState::Judged !== $latest['state']) {
            return ReviewStatus::InReview;
        }

        // Before the verdict, because red CI on the head is the builder's to fix whatever the reviewers said, and nobody else can act until it is green again.
        if ($this->heads->isRedSince($project, $change, $this->startOf($latest['id']))) {
            return ReviewStatus::WithBuilder;
        }

        return match ($latest['published']) {
            HeadStatus::Success => ReviewStatus::Approved,
            HeadStatus::Failure => ReviewStatus::WithBuilder,
            // Waiting on you, because only an owner ask publishes pending: an approved protected head that needs the owner's approval (docs/architecture/handed-to-intakt.md).
            HeadStatus::Pending => ReviewStatus::WaitingOnYou,
            HeadStatus::Error, null => ReviewStatus::InReview,
        };
    }

    // Cut to the whole second, because the ledger keeps a line's time to the second, so a red line written in the second the round opened would otherwise read as older than the round. A round id without a time (none is written so) lets the newest CI line decide alone.
    private function startOf(Uuid $round): DateTimeImmutable
    {
        $opened = $round instanceof TimeBasedUidInterface ? $round->getDateTime() : new DateTimeImmutable('@0');

        return $opened->setTime((int) $opened->format('G'), (int) $opened->format('i'), (int) $opened->format('s'));
    }
}
