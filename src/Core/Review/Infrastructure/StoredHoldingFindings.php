<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\ChangeEscalations;
use Intakt\Core\Review\Contract\ChangeRequests;
use Intakt\Core\Review\Contract\EscalationStillPending;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\HoldingFindings;
use Intakt\Core\Review\Contract\RoundStalls;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\TaskHandedOverAtReviewBudget;
use Intakt\Core\Review\Contract\TaskHandedOverOnRecurringP1;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Review\UseCase\RunReviewRound\StoredFindings;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Plugin\Forge\Contract\CommitId;
use Override;

final readonly class StoredHoldingFindings implements HoldingFindings
{
    public function __construct(
        private ReviewRounds $rounds,
        private RoundStalls $stalls,
        private ChangeEscalations $escalations,
        private ChangeRequests $requests,
        private WatchedHeads $heads,
        private StoredFindings $findings,
        private RoundLedgerReading $ledger,
    ) {
    }

    #[Override]
    public function mostSevereAt(string $project, string $change, CommitId $head): ?Finding
    {
        if ($this->isUnderReview($project, $change)) {
            return null;
        }

        $round = $this->rounds->latestJudgedAt($project, $change, $head->hash);

        if (!$round instanceof ReviewRound || $this->heads->isListedHeadRedSince(new ListedHead($project, $change, $head->hash), $round->id()->toRfc4122())) {
            return null;
        }

        return $this->mostSevere($this->holding($project, $change, $round));
    }

    // Until its verdict is on the pull request, and through the strong tier's second look at a P1. A round past its wait ceiling runs no more, whatever its row says, so it hides no finding for good.
    private function isUnderReview(string $project, string $change): bool
    {
        $latest = $this->rounds->latestPublicationOf($project, $change);

        if (null === $latest) {
            return false;
        }

        if ((RoundState::Judged !== $latest['state'] || null === $latest['published']) && !$this->stalls->pastItsWaitCeiling($latest['id']->toRfc4122())) {
            return true;
        }

        return $this->isEscalating($project, $change);
    }

    private function isEscalating(string $project, string $change): bool
    {
        try {
            $this->escalations->outcomeAtLatestHead($project, $change);
        } catch (EscalationStillPending) {
            return true;
        } catch (TaskHandedOverOnRecurringP1|TaskHandedOverAtReviewBudget) {
            // Decided, so the finding holds the head and nothing looks at it any more.
            return false;
        }

        return false;
    }

    // The builder's entries only while the published verdict asks for changes, because an approval may name suggestions too; the owner's only until the owner's approval of the round, and never a P3.
    /**
     * @return list<Finding>
     */
    private function holding(string $project, string $change, ReviewRound $round): array
    {
        $head = $round->identity()->commits->head;
        $asksForChanges = $this->requests->areAskedOn($project, $change, $head);
        $waitsOnTheOwner = null !== $this->heads->ownerFindingsOpenAt($project, $change, $head->hash);

        return array_values(array_filter(
            $this->findings->actListOf($round, $this->ledger->judgeDoneOf($round->id()->toRfc4122())),
            static fn (Finding $finding): bool => FixableBy::Owner === $finding->fixable_by ? $waitsOnTheOwner && $finding->waitsOnTheOwner() : $asksForChanges,
        ));
    }

    /**
     * @param list<Finding> $findings
     */
    private function mostSevere(array $findings): ?Finding
    {
        foreach (Severity::cases() as $severity) {
            $finding = array_find($findings, static fn (Finding $finding): bool => $severity === $finding->severity);

            if ($finding instanceof Finding) {
                return $finding;
            }
        }

        return null;
    }
}
