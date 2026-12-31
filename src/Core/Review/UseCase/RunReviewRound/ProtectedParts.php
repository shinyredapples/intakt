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
use Intakt\Core\Watcher\Contract\HandedOverChanges;

// From the list the owner's request goes by (OwnerAsks), because a protected path the reviewer is not told of would get no class and the owner would be asked for nothing.
final readonly class ProtectedParts
{
    public function __construct(
        private HandedOverChanges $handed,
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

        // The paths alone only beside a whole diff shown uncut, because a cut one can leave out the very part the class is of.
        if (!$scope->since instanceof ScopedReReview && !$this->cut->cuts($scope->diff)) {
            return $scope->withProtectedPart(new ProtectedPart($changes));
        }

        // The scope kept also when the part is too long to show, because the findings are judged on it; the prompt then notes the missing part (ProtectedPartMessages). The whole diff for unreadable paths, because the whole change then counts as protected.
        return $scope->withProtectedPart(new ProtectedPart($changes, null === $changes->unreadable ? $this->partOf->of($round->diff(), $changes->paths) : $round->diff()));
    }

    // Null unless the change is handed to Intakt, because no other change's class raises a request (QueueTheVerdictRequest), so its reviewers are spared the part. Null for a round without a commit too, because no list of protected paths can be read for it.
    private function protectedChangesOf(ReviewRound $round): ?ProtectedChanges
    {
        $head = $round->headHash();

        return null === $head || !$this->handed->isHandedToIntakt($round->project(), $round->change()) ? null : $this->heads->of($round->project(), $head);
    }
}
