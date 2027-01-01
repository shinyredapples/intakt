<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\ReplayMark;
use Intakt\Core\Review\Contract\ReviewLane;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;

// One home for a round's place among its change's reviewed heads, because the verdict step and a reviewer waiting for a substitute must agree on when a split vote converges.
final readonly class ReviewedHeads
{
    public function __construct(
        private ReviewRounds $rounds,
        private RoundLedgerReading $ledger,
    ) {
    }

    // Counted by distinct heads of earlier judged rounds, because a retry, a re-review of the same head, a round left unjudged or one in which no Code reviewer gave a vote gave the change no new head to converge on.
    public function positionOf(ReviewRound $round): int
    {
        $earlier = array_filter($this->rounds->ofChange($round), fn (ReviewRound $other): bool => $other->number() < $round->number() && RoundState::Judged === $other->state() && !$other->sharesHeadWith($round) && $this->codeReviewerVoted($other));
        $heads = array_filter(array_map(static fn (ReviewRound $other): ?string => $other->headHash(), $earlier), static fn (?string $head): bool => null !== $head);

        return count(array_unique($heads)) + 1;
    }

    // A counted vote of a Code reviewer that is not blocked, because a head on which every Code reviewer failed or was blocked was never reviewed; none for a round judged before votes were counted, so such a round gives no reviewed head and the split comes no earlier. None for a replay either, because its votes were never given on that head.
    private function codeReviewerVoted(ReviewRound $earlier): bool
    {
        if (ReplayMark::Replay === $earlier->replayMark()) {
            return false;
        }

        $decided = $this->ledger->judgeDoneOf($earlier->id()->toRfc4122());
        // None for a clean merge of main either, because its votes were given on the head before it, which already counts.
        $votes = null === $decided?->keptFrom ? $decided->votes ?? [] : [];

        return array_any($earlier->reviewers(), static fn (RoundReviewer $reviewer): bool => ReviewLane::Code === ReviewLane::ofRole($reviewer->roleName()) && Decision::Blocked !== ($votes[$reviewer->id()->toRfc4122()] ?? Decision::Blocked));
    }
}
