<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use DateTimeImmutable;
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
use Intakt\Core\Watcher\Contract\ProtectedAskState;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadStatus;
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

        $published = $this->publishedOn($project, $change, $head);
        $round = array_first($published);

        if (!$round instanceof ReviewRound || $this->heads->isListedHeadRedSince(new ListedHead($project, $change, $head->hash), $round->id()->toRfc4122())) {
            return null;
        }

        return $this->mostSevere([...$this->buildersOf($project, $change, $round), ...$this->ownersOf($published, $this->heads->ownerFindingsOpenAt($project, $change, $head->hash))]);
    }

    // On this head alone, unlike LatestRoundStatus, because the published status of an older head proves nothing here. A pending status stands for a protected head, so only the owner's recorded approval settles it, of this head or of the same decision on another one; a status that was never kept proves no approval.
    #[Override]
    public function lacksApprovalAt(string $project, string $change, CommitId $head): bool
    {
        if ($this->isUnderReview($project, $change)) {
            return false;
        }

        return match (array_first($this->publishedOn($project, $change, $head))?->publishedStatus()) {
            HeadStatus::Success => false,
            HeadStatus::Pending => ProtectedAskState::Approved !== $this->heads->protectedAskStateAt($project, $change, $head->hash),
            HeadStatus::Failure, HeadStatus::Error, null => true,
        };
    }

    // A round past its wait ceiling runs no more, whatever its row says, so it hides nothing that holds the head for good.
    #[Override]
    public function isUnderReview(string $project, string $change): bool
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

    // Newest first, and published rounds only, because a newer judged round that never reached the pull request replaces nothing there, as StoredChangeRequests::areAskedOn() decides.
    /**
     * @return list<ReviewRound>
     */
    private function publishedOn(string $project, string $change, CommitId $head): array
    {
        return array_values(array_filter(
            $this->rounds->ofEverySpelling($project, $change),
            static fn (ReviewRound $round): bool => RoundState::Judged === $round->state() && $round->publishedAt() instanceof DateTimeImmutable && $round->identity()->commits->head->hash === $head->hash,
        ));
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

    // Only while the published verdict asks for changes, because an approval may name suggestions too.
    /**
     * @return list<Finding>
     */
    private function buildersOf(string $project, string $change, ReviewRound $round): array
    {
        if (!$this->requests->areAskedOn($project, $change, $round->identity()->commits->head)) {
            return [];
        }

        return array_values(array_filter($this->actListOf($round), static fn (Finding $finding): bool => FixableBy::Owner !== $finding->fixable_by));
    }

    // Of the round whose publication still waits on the owner, because a newer round may hold other findings; never a P3.
    /**
     * @param list<ReviewRound> $published
     *
     * @return list<Finding>
     */
    private function ownersOf(array $published, ?string $asked): array
    {
        $round = array_find($published, static fn (ReviewRound $round): bool => $round->id()->toRfc4122() === $asked);

        return $round instanceof ReviewRound ? array_values(array_filter($this->actListOf($round), static fn (Finding $finding): bool => $finding->waitsOnTheOwner())) : [];
    }

    /**
     * @return list<Finding>
     */
    private function actListOf(ReviewRound $round): array
    {
        return $this->findings->actListOf($round, $this->ledger->judgeDoneOf($round->id()->toRfc4122()));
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
