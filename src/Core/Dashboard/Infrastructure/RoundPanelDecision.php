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

        $votes = array_map(static fn (ReviewerOutcome $outcome): PanelVerdict => new PanelVerdict(Tier::from($outcome->tier), new Verdict(self::voteOf($outcome, $counted), [], [], []), ReviewLane::ofRole($outcome->role)), $round->outcomes);
        $unstarted = array_fill(0, max(0, $round->reviewers - count($votes)), new PanelVerdict(Tier::Standard, new Verdict(Decision::Blocked, [], [], [])));

        return $round->decidedAs($this->decision->of($round->quorum, [...$votes, ...$unstarted]));
    }

    // A reviewer without a verdict votes as blocked, as in the Review module, so a failed or unstarted reviewer never helps a quorum; an answer counts as the judge step recorded it, as the console counts it.
    /**
     * @param array<string, Decision> $counted
     */
    private static function voteOf(ReviewerOutcome $outcome, array $counted): Decision
    {
        if (ReviewerProgress::Answered !== $outcome->progress) {
            return Decision::Blocked;
        }

        return $counted[$outcome->id] ?? $outcome->decision ?? Decision::Blocked;
    }
}
