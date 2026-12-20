<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Closure;
use Intakt\Core\Review\Contract\RecordedIdentityMalformed;
use Intakt\Core\Review\Contract\ScopedReReview;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Domain\ReReviewScope;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\Infrastructure\DeltaSinceReview;
use Intakt\Core\Review\Infrastructure\ReviewerAnswer\Verdict as ReviewerAnswer;
use Intakt\Plugin\Forge\Contract\CommitId;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\SerializerInterface;

// Scoped per reviewer, because each one last reviewed its own head and a reviewer that missed a round must still see what changed since (docs/design/05-architecture/07-reviews.md).
final readonly class ScopedReReviews
{
    public function __construct(
        private ReviewRounds $rounds,
        #[Target('stored')]
        private SerializerInterface $serializer,
        private DeltaSinceReview $delta = new DeltaSinceReview(),
    ) {
    }

    // Chosen on the part of the diff the reviewer's lane is shown, because a delta that leaves the docs unchanged gives the Technical writer nothing to judge or cite.
    /**
     * @param Closure(string): string $partOf
     */
    public function scopeOf(RoundReviewer $reviewer, Closure $partOf): ReReviewScope
    {
        $round = $reviewer->round();
        $whole = $partOf($round->diff());
        $since = $this->lastReviewBy($reviewer);

        if (!$since instanceof ScopedReReview) {
            return ReReviewScope::whole($whole);
        }

        $delta = $this->deltaSince($round, $since);

        return ReReviewScope::of($whole, null === $delta ? null : $partOf($delta), $since);
    }

    // The newest earlier round of the change in which the same role gave a verdict of its own; Intakt's failure verdicts judged nothing, so they scope nothing.
    private function lastReviewBy(RoundReviewer $reviewer): ?ScopedReReview
    {
        $round = $reviewer->round();
        $last = null;

        foreach ($this->rounds->ofChange($round) as $earlier) {
            $head = $earlier->headHash();
            $verdict = $earlier->number() < $round->number() && null !== $head ? $this->verdictOfRole($earlier, $reviewer->roleName()) : null;

            if ($verdict instanceof Verdict) {
                $last = new ScopedReReview($head, $verdict);
            }
        }

        return $last;
    }

    private function verdictOfRole(ReviewRound $round, string $role): ?Verdict
    {
        foreach ($round->reviewers() as $reviewer) {
            $json = $reviewer->verdictJson();

            if ($reviewer->roleName() !== $role || null === $json) {
                continue;
            }

            // Read as the reviewer's answer format, because a stored round holds the JSON that format defines.
            $verdict = $this->serializer->deserialize($json, ReviewerAnswer::class, JsonEncoder::FORMAT)->toVerdict();

            return $verdict->isFailedReview() ? null : $verdict;
        }

        return null;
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
