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

        if (!$scope->since instanceof ScopedReReview) {
            return $scope->withProtectedPart(new ProtectedPart($changes));
        }

        // The whole diff, because the whole change then counts as protected. Beside the delta also when it is too long to show, because the whole diff in its place would be cut too and cost the reviewer its delta.
        if (null !== $changes->unreadable) {
            return $scope->withProtectedPart(new ProtectedPart($changes, $round->diff()));
        }

        $paths = new ProtectedPart($changes);
        $part = new ProtectedPart($changes, $this->partOf->of($round->diff(), $changes->paths));

        // Shown the whole diff instead of a part too long for one prompt text, because a review job gets a cut diff as a file too. Not when the paths alone are too long, because the whole diff names no path the change took back.
        return $this->cut->cuts($part->untrustedText()) && !$this->cut->cuts($paths->untrustedText())
            ? ReReviewScope::whole($round->diff())->withProtectedPart($paths)
            : $scope->withProtectedPart($part);
    }

    // Null unless the change is handed to Intakt, because no other change's class raises a request (QueueTheVerdictRequest), so its reviewers are spared the part. Null for a round without a commit too, because no list of protected paths can be read for it.
    private function protectedChangesOf(ReviewRound $round): ?ProtectedChanges
    {
        $head = $round->headHash();

        return null === $head || !$this->handed->isHandedToIntakt($round->project(), $round->change()) ? null : $this->heads->of($round->project(), $head);
    }
}
