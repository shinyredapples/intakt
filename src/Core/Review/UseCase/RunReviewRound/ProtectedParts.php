<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Git\Contract\ProtectedChanges;
use Intakt\Core\Git\Contract\ProtectedHeads;
use Intakt\Core\Review\Contract\PromptCut;
use Intakt\Core\Review\Contract\ProtectedPart;
use Intakt\Core\Review\Contract\ScopedReReview;
use Intakt\Core\Review\Domain\ReReviewScope;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Infrastructure\ProtectedPartOfDiff;

// From the list the owner's request goes by (OwnerAsks), because a protected path the reviewer is not told of would get no class and the owner would be asked for nothing.
final readonly class ProtectedParts
{
    public function __construct(
        private ProtectedHeads $heads,
        private PromptCut $cut,
        private ProtectedPartOfDiff $partOf = new ProtectedPartOfDiff(),
    ) {
    }

    public function addedTo(ReReviewScope $scope, ReviewRound $round): ReReviewScope
    {
        $changes = $this->protectedChangesOf($round);

        if (!$changes instanceof ProtectedChanges || !$changes->touchesProtectedPaths()) {
            return $scope;
        }

        if (!$scope->since instanceof ScopedReReview) {
            return $scope->withProtectedPart(new ProtectedPart($changes));
        }

        // The whole diff when the paths could not be read, because the whole change then counts as protected.
        $diff = null === $changes->unreadable ? $this->partOf->of($round->diff(), $changes->paths) : $round->diff();

        // Shown the whole diff instead of a part too long for one prompt text, because its class would rest on a cut part while the rules for a cut diff already refuse such an approval.
        return $this->cut->cuts($diff)
            ? ReReviewScope::whole($round->diff())->withProtectedPart(new ProtectedPart($changes))
            : $scope->withProtectedPart(new ProtectedPart($changes, $diff));
    }

    // Null for a round without a commit, because no list of protected paths can be read for it and the owner is never asked about it.
    private function protectedChangesOf(ReviewRound $round): ?ProtectedChanges
    {
        $head = $round->headHash();

        return null === $head ? null : $this->heads->of($round->project(), $head);
    }
}
