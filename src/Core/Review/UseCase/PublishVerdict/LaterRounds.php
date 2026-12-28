<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\UseCase\DecideRound\UnjudgedRounds;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;

// What the later rounds of an approved head say about asking the owner, because an earlier approval does not speak for every review of the head: docs/architecture/handed-to-intakt.md
final readonly class LaterRounds
{
    public function __construct(
        private ReviewRounds $rounds,
        private UnjudgedRounds $unjudged,
        private VerdictForTheLoop $verdicts,
    ) {
    }

    // Null when none holds the request. An objection first, because it stands whatever a round that still runs will say. Impure for the static analysis, because another worker can open or end a round between two calls.
    /**
     * @phpstan-impure
     */
    public function holdOn(ReviewRound $round): ?OwnerAskStep
    {
        $later = $this->after($round);
        $ended = array_filter($later, $this->endedUnjudged(...));

        return match (true) {
            array_any($ended, $this->verdicts->asksForChanges(...)) => OwnerAskStep::Outvoted,
            count($ended) < count($later) => OwnerAskStep::Deferred,
            default => null,
        };
    }

    // Whether this later round ended without a word on the head while the approval before it still waits for the owner, because a withdrawn approval leaves nothing that the later round's failure could wrongly replace.
    public function leavesTheWaitStanding(ReviewRound $round): bool
    {
        return $this->endedUnjudged($round)
            && !$this->verdicts->asksForChanges($round)
            && $this->rounds->verdictAt($round->project(), $round->change(), $round->identity()->commits->head)->stillWaitsForTheOwner();
    }

    /**
     * @return list<ReviewRound>
     */
    private function after(ReviewRound $round): array
    {
        $ofHead = array_values(array_filter($this->rounds->ofEverySpelling($round->project(), $round->change()), static fn (ReviewRound $other): bool => $other->sharesHeadWith($round)));

        return array_slice($ofHead, 0, array_find_key($ofHead, static fn (ReviewRound $other): bool => $other->id()->equals($round->id())));
    }

    private function endedUnjudged(ReviewRound $round): bool
    {
        return $this->unjudged->endedUnjudged($round->id(), $round->state());
    }
}
