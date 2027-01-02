<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Review\Contract\RecordedIdentityMalformed;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\EscalatedHeads;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Plugin\Forge\Contract\OwnerDecisionKind;

// Whether nothing newer stands against a judged round, because a clean merge that kept its decision would undo the owner's send-back, an escalation or a later review: docs/architecture/review-flow.md#a-kept-decision
final readonly class SettledHeads
{
    public function __construct(
        private ReviewRounds $rounds,
        private RoundLedgerReading $ledger,
        private EscalatedHeads $escalated,
        private WatchedHeads $heads,
    ) {
    }

    // Asked of every round that holds the decision, because the owner or a reviewer can still speak on an earlier head after main was merged into it, and their word on one merge is about the next merge of the same head too.
    /**
     * @throws RecordedIdentityMalformed
     */
    public function isSettled(ReviewRound $round): bool
    {
        $newestFirst = $this->rounds->ofEverySpelling($round->project(), $round->change());

        return array_all(
            $this->holdersOfTheDecisionOf($round, $newestFirst),
            fn (ReviewRound $holder): bool => !$holder->hasStaleVerdicts() && !$this->isSentBack($holder) && !$this->escalated->hold($holder, $newestFirst) && !$this->isReviewedAgain($holder, $newestFirst),
        );
    }

    // The round itself, and every round whose decision was first given where this one's was, because two merges of one head kept it side by side and neither names the other.
    /**
     * @param list<ReviewRound> $ofChange
     *
     * @return list<ReviewRound>
     */
    private function holdersOfTheDecisionOf(ReviewRound $round, array $ofChange): array
    {
        $keptFrom = [];
        foreach ($ofChange as $other) {
            $id = $other->id()->toRfc4122();
            $keptFrom[$id] = $this->ledger->judgeDoneOf($id)?->keptFrom;
        }

        $first = self::firstOf($round->id()->toRfc4122(), $keptFrom);

        return [$round, ...array_values(array_filter($ofChange, static fn (ReviewRound $other): bool => !$other->id()->equals($round->id()) && $first === self::firstOf($other->id()->toRfc4122(), $keptFrom)))];
    }

    /**
     * @param array<string, ?string> $keptFrom
     */
    private static function firstOf(string $round, array $keptFrom): string
    {
        while (null !== $before = $keptFrom[$round] ?? null) {
            $round = $before;
        }

        return $round;
    }

    /**
     * @throws RecordedIdentityMalformed
     */
    private function isSentBack(ReviewRound $round): bool
    {
        $listed = new ListedHead($round->project(), $round->change(), $round->identity()->commits->head->hash);

        return OwnerDecisionKind::Changes === $this->heads->ownerDecisionOn($listed)?->kind;
    }

    // Whatever became of the later round, because one still open or given up on can hold an objection, and a withdrawn one says the head was refused.
    /**
     * @param list<ReviewRound> $newestFirst
     */
    private function isReviewedAgain(ReviewRound $round, array $newestFirst): bool
    {
        $newest = array_find($newestFirst, static fn (ReviewRound $other): bool => $other->sharesHeadWith($round));

        return $newest instanceof ReviewRound && !$newest->id()->equals($round->id());
    }
}
