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
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Contract\ListedHeads;
use Intakt\Core\Watcher\Contract\PublishedReviews;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Symfony\Component\Clock\ClockInterface;

// Queued only for a round whose recorded budget outcome is `merge`, so nothing here decides again when the budget merges a head (docs/architecture/review-flow.md#the-round-budget).
#[AsCommandHandler]
final readonly class HandBudgetHeadToLandingHandler
{
    // Waited, because landing refuses a pull request edited after its head was handed over, and the forge stamps the verdict's comment and label with a clock that may run ahead of this one.
    private const string AFTER_PUBLICATION = '+1 minute';

    public function __construct(
        private ReviewRounds $rounds,
        private ChangePublications $publications,
        private PublishedReviews $published,
        private ListedHeads $listed,
        private LandingExclusions $exclusions,
        private BudgetHandOffs $handOffs,
        private LandingQueue $landing,
        private ClockInterface $clock,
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

        $listed = $this->listed->of($round->project(), $round->change());
        $exclusion = $this->exclusionOf($round, $listed, $decidedAt);

        if ($exclusion instanceof BudgetHeadOutcome || !$listed instanceof ListedHead) {
            $this->handOffs->settle($round, $exclusion ?? BudgetHeadOutcome::Replaced);

            return;
        }

        $this->waitForThePublication($round, $decidedAt);
        $this->handToLanding($round, $listed);
    }

    private function exclusionOf(ReviewRound $round, ?ListedHead $listed, DateTimeImmutable $decidedAt): ?BudgetHeadOutcome
    {
        if ($this->handOffs->isPastItsDeadline($round)) {
            return BudgetHeadOutcome::Overdue;
        }

        try {
            return $this->exclusions->of($round, $listed);
        } catch (EscalationStillPending $pending) {
            return $this->handOffs->isOverdue($decidedAt) ? BudgetHeadOutcome::EscalationPending : throw HandOffNotDue::whileEscalating($round->change(), $pending);
        }
    }

    // Only for a verdict the project publishes. The timeout ends only the wait for a missing one, because a publication that comes late edits the pull request like any other.
    private function waitForThePublication(ReviewRound $round, DateTimeImmutable $decidedAt): void
    {
        if (!$this->published->arePublishedFor($round->project(), $round->change())) {
            return;
        }

        $publishedAt = $round->publishedAt();
        $isDue = $publishedAt instanceof DateTimeImmutable
            ? $publishedAt->modify(self::AFTER_PUBLICATION) <= $this->clock->now()
            : $this->handOffs->isOverdue($decidedAt);

        if (!$isDue) {
            throw HandOffNotDue::whilePublishing($round->change());
        }
    }

    // Under the address the forge lists, because the landing queue drops a head whose exact address the next listing does not hold, and a round stores its own in lower case.
    private function handToLanding(ReviewRound $round, ListedHead $listed): void
    {
        $this->landing->handReadyHead($listed->project, new ChangeId($listed->change), new CommitId($listed->head));
        $this->handOffs->settle($round, BudgetHeadOutcome::HandedToLanding);
    }
}
