<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Review\Contract\AskAboutVerdict;
use Intakt\Core\Review\Contract\ProtectedClass;
use Intakt\Core\Review\Contract\ReviewLane;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictNeed;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\UseCase\ReadVerdicts\StoredVerdicts;

// One home for what a stored verdict asks of the owner, because its arrival and the watcher's later pass must find the same need.
final readonly class VerdictNeeds
{
    public function __construct(
        private StoredVerdicts $verdicts,
    ) {
    }

    // Only the code lane, because the Technical writer reads no protected part.
    public function requestOf(RoundReviewer $reviewer): ?AskAboutVerdict
    {
        $verdict = ReviewLane::Code === ReviewLane::ofRole($reviewer->roleName()) ? $this->verdicts->ofReviewer($reviewer) : null;
        $need = $verdict instanceof Verdict ? $this->needShownBy($verdict) : null;
        $round = $reviewer->round();

        return $need instanceof VerdictNeed
            ? new AskAboutVerdict($round->id()->toRfc4122(), $round->identity()->commits->head, $need, $reviewer->roleName(), $verdict->protected_reason)
            : null;
    }

    // A loosening class first, because the refused approval of a cut change keeps it (Verdict::refusedAsCut()). Nothing else from Intakt's own failure verdicts, because no reviewer judged the head there, so the decision stays with whoever else asks. No class counts as loosening, and whether the head is protected is read later, because git must not run inside the transaction that stores the verdict.
    private function needShownBy(Verdict $verdict): ?VerdictNeed
    {
        return match (true) {
            ProtectedClass::Loosens === $verdict->protected => VerdictNeed::LooseningClass,
            !$verdict->protected instanceof ProtectedClass && !$verdict->isFailedReview() => VerdictNeed::MissingClass,
            default => null,
        };
    }
}
