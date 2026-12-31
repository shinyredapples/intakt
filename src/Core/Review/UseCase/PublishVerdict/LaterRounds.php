<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use DateTimeImmutable;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\UseCase\DecideRound\UnjudgedRounds;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Plugin\Forge\Contract\HeadStatus;

// What the later rounds of an approved head say about asking the owner, because an earlier approval does not speak for every review of the head: docs/architecture/handed-to-intakt.md
final readonly class LaterRounds
{
    public function __construct(
        private ReviewRounds $rounds,
        private UnjudgedRounds $unjudged,
        private VerdictForTheLoop $verdicts,
    ) {
    }

    // Whether a later round was withdrawn, in any state and before its withdrawal is published, because its head was refused after the approval before it, which then speaks for the head no more. Impure for the static analysis, because the mark is set without the publication lock.
    /**
     * @phpstan-impure
     */
    public function endTheWaitOf(ReviewRound $round): bool
    {
        return array_any($this->after($round), static fn (ReviewRound $later): bool => $later->hasStaleVerdicts());
    }

    // For an approval that waits, and until a look ended the looks, because CI, a review, main or a place in the owner's queue can change its wait at any time.
    public function leaveAnotherLookAt(ReviewRound $round): bool
    {
        return HeadStatus::Pending === $round->publishedStatus()
            && !$round->hasStaleVerdicts()
            && $round->isLookedAtAgain()
            && !$this->endTheWaitOf($round);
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

    // Whether this later round ended without a word on the head while the approval before it still waits for the owner, because an approval that was withdrawn, or that a round after it ended by its own withdrawal, leaves nothing that the later round's failure could wrongly replace.
    public function leavesTheWaitStanding(ReviewRound $round): bool
    {
        return $this->endedUnjudged($round)
            && !$this->verdicts->asksForChanges($round)
            && $this->rounds->verdictAt($round->project(), $round->change(), $round->identity()->commits->head)->stillWaitsForTheOwner()
            && !$this->endTheWaitOfTheNewestPublished($round);
    }

    /**
     * @return list<ReviewRound>
     */
    private function after(ReviewRound $round): array
    {
        $ofHead = $this->onTheHeadOf($round);

        return array_slice($ofHead, 0, array_find_key($ofHead, static fn (ReviewRound $other): bool => $other->id()->equals($round->id())));
    }

    /**
     * @return list<ReviewRound>
     */
    private function onTheHeadOf(ReviewRound $round): array
    {
        return array_values(array_filter($this->rounds->ofEverySpelling($round->project(), $round->change()), static fn (ReviewRound $other): bool => $other->sharesHeadWith($round)));
    }

    private function endedUnjudged(ReviewRound $round): bool
    {
        return $this->unjudged->endedUnjudged($round->id(), $round->state());
    }

    // Counted from the newest published round and not from the failed one, because the refused round lies between the two, while a mark from before a newer approval says nothing of that approval.
    private function endTheWaitOfTheNewestPublished(ReviewRound $round): bool
    {
        $published = array_find($this->onTheHeadOf($round), static fn (ReviewRound $other): bool => $other->publishedAt() instanceof DateTimeImmutable);

        return $published instanceof ReviewRound && $this->endTheWaitOf($published);
    }
}
