<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\HeadActList;
use Intakt\Core\Review\Domain\BuilderFeedback;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Review\UseCase\RunReviewRound\StoredFindings;
use Intakt\Plugin\Forge\Contract\CommitId;

final readonly class StoredHeadActList implements HeadActList
{
    public function __construct(
        private ReviewRounds $rounds,
        private StoredFindings $findings,
        private RoundLedgerReading $ledger,
    ) {
    }

    public function of(string $project, string $change, CommitId $head): array
    {
        $round = $this->rounds->latestJudgedAt($project, $change, $head->hash);

        if (!$round instanceof ReviewRound) {
            return [];
        }

        return new BuilderFeedback()->actListOf($this->findings->actListOf($round, $this->ledger->judgeDoneOf($round->id()->toRfc4122())));
    }
}
