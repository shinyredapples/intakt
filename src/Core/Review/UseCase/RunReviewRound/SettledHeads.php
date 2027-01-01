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

    // Asked of every round the decision was kept from too, because the owner or a reviewer can still speak on an earlier head after main was merged into it.
    /**
     * @throws RecordedIdentityMalformed
     */
    public function isSettled(ReviewRound $round): bool
    {
        $newestFirst = $this->rounds->ofEverySpelling($round->project(), $round->change());

        for ($decided = $round; $decided instanceof ReviewRound; $decided = $this->keptBy($decided, $newestFirst)) {
            if ($this->isSentBack($decided) || $this->escalated->hold($decided, $newestFirst) || $this->isReviewedAgain($decided, $newestFirst)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<ReviewRound> $ofChange
     */
    private function keptBy(ReviewRound $round, array $ofChange): ?ReviewRound
    {
        $kept = $this->ledger->judgeDoneOf($round->id()->toRfc4122())?->keptFrom;

        return array_find($ofChange, static fn (ReviewRound $other): bool => $other->id()->toRfc4122() === $kept);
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
