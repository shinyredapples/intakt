<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\ReviewChange;

use Intakt\Core\Review\Contract\RoundEndingLookup;
use Intakt\Core\Review\Contract\RoundEndings;
use Intakt\Core\Review\UseCase\DecideRound\FailedVerdictSteps;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerPanels;
use Symfony\Component\Clock\ClockInterface;

final readonly class StoredRoundEndings implements RoundEndings
{
    public function __construct(
        private FailedVerdictSteps $failedJudgings,
        private ReviewerPanels $panels,
        private ClockInterface $clock,
        private UpperWait $upperWait = new UpperWait(),
        private RoundEndReasons $reasons = new RoundEndReasons(),
    ) {
    }

    // The failure transport still counts, because a judging parked there before the DispatchOnFailureStamp (#1848) has no ledger record and has failed all the same.
    public function lookup(): RoundEndingLookup
    {
        return new StoredRoundEndingLookup(
            $this->failedJudgings->recordedTimes(),
            $this->failedJudgings,
            $this->panels,
            $this->clock,
            $this->upperWait,
            $this->reasons,
        );
    }
}
