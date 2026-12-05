<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Review\Contract\ChangeRequests;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\UseCase\PublishVerdict\VerdictForTheLoop;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadStatus;

final readonly class StoredChangeRequests implements ChangeRequests
{
    public function __construct(
        private ReviewRounds $rounds,
        private VerdictForTheLoop $verdicts,
    ) {
    }

    public function areAskedOn(string $project, string $change, CommitId $head): bool
    {
        $round = $this->rounds->latestJudgedAt($project, $change, $head->hash);

        // Published only, because a verdict still queued may never reach the pull request: a publication that refuses its text publishes an error status instead and records no publication.
        if (!$round instanceof ReviewRound || !$round->publishedAt() instanceof DateTimeImmutable) {
            return false;
        }

        $verdict = $this->verdicts->of($round);

        // With a comment only, because the loop also publishes a failure without one when it withdraws its review of a head that no longer boots, which asks for no change.
        return HeadStatus::Failure === $verdict->status && null !== $verdict->comment;
    }
}
