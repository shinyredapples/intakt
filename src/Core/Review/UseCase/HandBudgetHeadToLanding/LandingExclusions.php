<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\HandBudgetHeadToLanding;

use Intakt\Core\Review\Contract\ChangeEscalations;
use Intakt\Core\Review\Contract\EscalationStillPending;
use Intakt\Core\Review\Contract\TaskHandedOverAtReviewBudget;
use Intakt\Core\Review\Contract\TaskHandedOverOnRecurringP1;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\UseCase\PublishVerdict\VerdictForTheLoop;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\ReviewerForLoop\Contract\ProjectMode;
use Intakt\Core\ReviewerForLoop\Contract\ProjectModes;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Plugin\Forge\Contract\OwnerDecisionKind;

// Only what the budget's recorded outcome cannot know, because it was decided with the round and these can change until the hand-off; everything about the head itself is landing's to check.
final readonly class LandingExclusions
{
    public function __construct(
        private ProjectModes $modes,
        private ReviewRounds $rounds,
        private VerdictForTheLoop $verdicts,
        private WatchedHeads $heads,
        private ChangeEscalations $escalations,
    ) {
    }

    /**
     * @throws EscalationStillPending
     */
    public function of(ReviewRound $round, ?ListedHead $listed): ?BudgetHeadOutcome
    {
        return match (true) {
            ProjectMode::ReviewerForLoop === $this->modes->of($round->project()) => BudgetHeadOutcome::OnlyReviewed,
            $round->hasStaleVerdicts() => BudgetHeadOutcome::VerdictsWithdrawn,
            !$listed instanceof ListedHead, $listed->head !== $round->headHash(), !$this->isTheNewestOfItsChange($round) => BudgetHeadOutcome::Replaced,
            OwnerDecisionKind::Changes === $this->heads->ownerDecisionOn($listed)?->kind => BudgetHeadOutcome::SentBackByTheOwner,
            $this->hasAnOpenOwnerFinding($round, $listed) => BudgetHeadOutcome::OwnerFindingOpen,
            $this->isWithTheMaintainer($round) => BudgetHeadOutcome::WithTheMaintainer,
            default => null,
        };
    }

    private function isTheNewestOfItsChange(ReviewRound $round): bool
    {
        return true === array_first($this->rounds->ofEverySpelling($round->project(), $round->change()))?->id()->equals($round->id());
    }

    // From the round's own act list too, because a verdict that is not published writes no line of its owner findings. That list knows no approval, so the owner's standing one is asked for first: it settles every owner finding of the head.
    private function hasAnOpenOwnerFinding(ReviewRound $round, ListedHead $listed): bool
    {
        if (OwnerDecisionKind::Approval === $this->heads->ownerDecisionOn($listed)?->kind) {
            return false;
        }

        return OwnerFindings::Open === $this->verdicts->publicationOf($round)->ownerFindings
            || null !== $this->heads->ownerFindingsOpenAt($round->project(), $round->change(), (string) $round->headHash());
    }

    /**
     * @throws EscalationStillPending
     */
    private function isWithTheMaintainer(ReviewRound $round): bool
    {
        try {
            $this->escalations->outcomeAtLatestHead($round->project(), $round->change());

            return false;
        } catch (TaskHandedOverOnRecurringP1|TaskHandedOverAtReviewBudget) {
            return true;
        }
    }
}
