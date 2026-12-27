<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\HandBudgetHeadToLanding;

use DateTimeImmutable;
use Intakt\Core\Merge\Contract\LandingQueue;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Core\Review\Contract\EscalationStillPending;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\UseCase\PublishVerdict\ChangePublications;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Watcher\Contract\LastRead;
use Intakt\Core\Watcher\Contract\ListedHeads;
use Intakt\Core\Watcher\Contract\PublishedReviews;

// Queued only for a round whose recorded budget outcome is `merge`, so nothing here decides again when the budget merges a head (docs/architecture/review-flow.md#the-round-budget).
#[AsCommandHandler]
final readonly class HandBudgetHeadToLandingHandler
{
    // The watcher's listing must begin this long after the publication, because landing refuses every change the watcher did not read, and the verdict's label is written just after the publication is recorded.
    private const string AFTER_PUBLICATION = '+1 minute';

    public function __construct(
        private ReviewRounds $rounds,
        private ChangePublications $publications,
        private PublishedReviews $published,
        private ListedHeads $listed,
        private LandingExclusions $exclusions,
        private BudgetHandOffs $handOffs,
        private LandingQueue $landing,
    ) {
    }

    // Under the locks a publication, an owner's approval, a new round and a judging of the change take, so none of them changes what was checked before the head is queued.
    public function __invoke(HandBudgetHeadToLanding $command): void
    {
        $round = $this->rounds->stored($command->roundId);

        $this->publications->whileHeld($round->project(), $round->change(), fn () => $this->rounds->withLockedRoundAndChange(
            $round->id(),
            fn (ReviewRound $locked) => $this->settleOnce($locked, $command->decidedAt),
        ));
    }

    private function settleOnce(ReviewRound $round, DateTimeImmutable $decidedAt): void
    {
        if ($this->handOffs->isSettled($round)) {
            return;
        }

        // Before the exclusions, because the watcher records a decision before it marks it read, so one behind this read is in the ledger they ask.
        $read = $this->listed->lastReadOf($round->project(), $round->change());
        $exclusion = $this->exclusionOf($round, $read, $decidedAt);

        if ($exclusion instanceof BudgetHeadOutcome || !$read instanceof LastRead) {
            $this->handOffs->settle($round, $exclusion ?? BudgetHeadOutcome::Replaced);

            return;
        }

        $this->waitForThePublication($round, $read, $decidedAt);
        $this->waitForTheOwnersDecision($round, $read);
        $this->handToLanding($round, $read);
    }

    private function exclusionOf(ReviewRound $round, ?LastRead $read, DateTimeImmutable $decidedAt): ?BudgetHeadOutcome
    {
        if ($this->handOffs->isPastItsDeadline($round)) {
            return BudgetHeadOutcome::Overdue;
        }

        try {
            $exclusion = $this->exclusions->of($round, $read?->head());
        } catch (EscalationStillPending $pending) {
            return $this->handOffs->isOverdue($decidedAt) ? BudgetHeadOutcome::EscalationPending : throw HandOffNotDue::whileEscalating($round->change(), $pending);
        }

        return $exclusion ?? ($this->isNeverReadInTime($round, $read, $decidedAt) ? BudgetHeadOutcome::Overdue : null);
    }

    // Because a head without a publication has no other deadline and its hand-off would come back forever. Counted from the newest change if that is later than the judging, because one listed a moment ago is read by one of the next passes.
    private function isNeverReadInTime(ReviewRound $round, ?LastRead $read, DateTimeImmutable $decidedAt): bool
    {
        return $read instanceof LastRead && !$read->coversTheOwnersDecision() && !$round->publishedAt() instanceof DateTimeImmutable && $this->handOffs->isOverdue(max($decidedAt, $read->change->updatedAt));
    }

    // Only for a verdict the project publishes. The timeout ends only the wait for a missing one, because a publication that comes late edits the pull request like any other.
    private function waitForThePublication(ReviewRound $round, LastRead $read, DateTimeImmutable $decidedAt): void
    {
        if (!$this->published->arePublishedFor($round->project(), $round->change())) {
            return;
        }

        $publishedAt = $round->publishedAt();
        $isDue = $publishedAt instanceof DateTimeImmutable
            ? $read->beganAtOrAfter($publishedAt->modify(self::AFTER_PUBLICATION))
            : $this->handOffs->isOverdue($decidedAt);

        if (!$isDue) {
            throw HandOffNotDue::whilePublishing($round->change());
        }
    }

    // A listing alone shows that something changed and not what, so a send-back it shows would count as known although nobody read it.
    private function waitForTheOwnersDecision(ReviewRound $round, LastRead $read): void
    {
        if (!$read->coversTheOwnersDecision()) {
            throw HandOffNotDue::whileUnread($round->change());
        }
    }

    // Under the address the forge lists, because the landing queue drops a head whose exact address the next listing does not hold, and a round stores its own in lower case.
    private function handToLanding(ReviewRound $round, LastRead $read): void
    {
        $this->landing->handListedHead($read->project, $read->change);
        $this->handOffs->settle($round, BudgetHeadOutcome::HandedToLanding);
    }
}
