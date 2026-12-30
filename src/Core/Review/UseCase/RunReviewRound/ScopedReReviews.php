<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Closure;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\RecordedIdentityMalformed;
use Intakt\Core\Review\Contract\ReviewLane;
use Intakt\Core\Review\Contract\ScopedReReview;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Domain\ReReviewScope;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\Infrastructure\DeltaSinceReview;
use Intakt\Core\Review\UseCase\ReadVerdicts\StoredVerdicts;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Plugin\Forge\Contract\CommitId;

// Scoped per reviewer, because each one last reviewed its own head and a reviewer that missed a round must still see what changed since (docs/design/05-architecture/07-reviews.md).
final readonly class ScopedReReviews
{
    public function __construct(
        private ReviewRounds $rounds,
        private StoredVerdicts $verdicts,
        private RoundLedgerReading $ledger,
        private ProtectedParts $protected,
        private DeltaSinceReview $delta = new DeltaSinceReview(),
    ) {
    }

    // With the protected part of the whole change for every lane but the docs one, whose reviewer gives no class.
    /**
     * @param Closure(string): string $partOf
     * @param list<Finding>           $known
     */
    public function scopeOf(RoundReviewer $reviewer, Closure $partOf, array $known): ReReviewScope
    {
        $scope = $this->diffScopeOf($reviewer, $partOf, $known);

        return ReviewLane::Docs === ReviewLane::ofRole($reviewer->roleName()) ? $scope : $this->protected->addedTo($scope, $reviewer->round());
    }

    // Chosen on the part of the diff the reviewer's lane is shown, because a delta that leaves the docs unchanged gives the Technical writer nothing to judge or cite. The findings of the brief decide too, because an earlier verdict may only show findings whose state the brief knows.
    /**
     * @param Closure(string): string $partOf
     * @param list<Finding>           $known
     */
    private function diffScopeOf(RoundReviewer $reviewer, Closure $partOf, array $known): ReReviewScope
    {
        $round =$reviewer->round();
        $whole = $partOf($round->diff());
        $last = $this->lastReviewBy($reviewer);
        $since = $last instanceof RoundReviewer ? $this->reviewShownAgain($last, $known) : null;

        if (!$since instanceof ScopedReReview) {
            return ReReviewScope::whole($whole);
        }

        $delta = $this->deltaSince($round, $since);

        return ReReviewScope::of($whole, null === $delta ? null : $partOf($delta), $since);
    }

    // The newest earlier round of the change in which the same role gave a verdict of its own; Intakt's failure verdicts judged nothing, so they scope nothing.
    private function lastReviewBy(RoundReviewer $reviewer): ?RoundReviewer
    {
        $round = $reviewer->round();
        $last = null;

        foreach ($this->rounds->ofChange($round) as $earlier) {
            if ($earlier->number() < $round->number() && null !== $earlier->headHash()) {
                $last = $this->reviewerThatAnswered($earlier, $reviewer->roleName()) ?? $last;
            }
        }

        return $last;
    }

    private function reviewerThatAnswered(ReviewRound $round, string $role): ?RoundReviewer
    {
        foreach ($round->reviewers() as $reviewer) {
            $verdict = $reviewer->roleName() === $role ? $this->verdicts->ofReviewer($reviewer) : null;

            if ($verdict instanceof Verdict) {
                return $verdict->isFailedReview() ? null : $reviewer;
            }
        }

        return null;
    }

    /**
     * @param list<Finding> $known
     */
    private function reviewShownAgain(RoundReviewer $last, array $known): ?ScopedReReview
    {
        $head = $last->round()->headHash();
        $verdict = $this->verdicts->ofReviewer($last);
        $earlier = $verdict instanceof Verdict ? $this->underLedgerIds($last, $verdict, $known) : null;

        return null === $head || !$earlier instanceof Verdict ? null : new ScopedReReview($head, $earlier);
    }

    // Null when the brief does not know every finding, because one shown under the reviewer's own id could name another reviewer's finding, and Intakt could not say whether it is open.
    /**
     * @param list<Finding> $known
     */
    private function underLedgerIds(RoundReviewer $last, Verdict $verdict, array $known): ?Verdict
    {
        if ([] === $verdict->findings) {
            return $verdict;
        }

        $ids = [...$this->ledger->reportedIdsOf($last)];
        $unknown = array_diff($ids, array_map(static fn (Finding $finding): string => $finding->id, $known));

        if ([] !== $unknown || count($ids) !== count($verdict->findings)) {
            return null;
        }

        return $verdict->withFindings(array_map(static fn (Finding $finding, string $id): Finding => $finding->withId($id), $verdict->findings, $ids));
    }

    // A round whose identity cannot be read names no base, so it gets the whole diff like any other fallback.
    private function deltaSince(ReviewRound $round, ScopedReReview $since): ?string
    {
        try {
            $commits = $round->identity()->commits;
        } catch (RecordedIdentityMalformed) {
            return null;
        }

        return $this->delta->of($round->checkoutRoot(), new CommitId($since->reviewedHead), $commits);
    }
}
