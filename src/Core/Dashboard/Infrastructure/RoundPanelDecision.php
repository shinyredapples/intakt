<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Dashboard\Domain\ReviewedRound;
use Intakt\Core\Dashboard\Domain\ReviewerOutcome;
use Intakt\Core\Dashboard\Domain\ReviewerProgress;
use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\PanelVerdict;
use Intakt\Core\Review\Contract\QuorumPolicy;
use Intakt\Core\Review\Contract\ReviewLane;
use Intakt\Core\Review\Contract\Verdict;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Kept apart from LedgerRounds, because a review page and a shown board card decide a judged round by the same rules; excluded from the container because LedgerRounds builds one per read.
#[Exclude]
final readonly class RoundPanelDecision
{
    public function __construct(private ChangeDecision $decision)
    {
    }

    // Only a judged round with a recorded quorum gets an outcome, because the console decides once the judge is done and a policy must never be guessed.
    /**
     * @param array<string, Decision> $counted
     */
    public function decided(ReviewedRound $round, array $counted): ReviewedRound
    {
        if (!$round->quorum instanceof QuorumPolicy) {
            return $round;
        }

        $votes = array_map(fn (ReviewerOutcome $outcome): PanelVerdict => new PanelVerdict(Tier::from($outcome->tier), new Verdict($this->voteOf($outcome, $counted), [], [], []), ReviewLane::ofRole($outcome->role)), $round->outcomes);

        return $round->decidedAs($this->decision->of($round->quorum, $this->decision->withSilentReviewers($votes, $round->reviewers)));
    }

    // Only an answered reviewer has given a verdict, so a failed or unstarted one votes as blocked.
    /**
     * @param array<string, Decision> $counted
     */
    private function voteOf(ReviewerOutcome $outcome, array $counted): Decision
    {
        $given = ReviewerProgress::Answered === $outcome->progress ? $outcome->decision : null;

        return $this->decision->voteOf($given, $counted[$outcome->id] ?? null);
    }
}
