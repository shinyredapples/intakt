<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Review\Contract\PublishReviewCyclesHandOver;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Intakt\Plugin\Forge\Contract\ReviewToken;

// One home for the hand-over's wording and token, so the delivery that posts and the pass that checks what is shown build the same answer.
final readonly class ReviewCycleAnswer
{
    // Fixed wording, because the calling loop matches it (issue #5261).
    private const string DESCRIPTION = 'Review cycles used up (%1$d of %1$d); handed over to the Maintainer';

    // Without repeating its status, so a redelivery that finds both the comment and the status writes nothing, and one cut off after the comment writes only the status (issue #5291); only while the change stands at the head, so a push between the check and the post publishes nothing.
    public function of(PublishReviewCyclesHandOver $command, ReviewCycleClaim $claim): PublishedVerdict
    {
        $head = new CommitId($command->head);
        $description = sprintf(self::DESCRIPTION, $claim->limit);

        return new PublishedVerdict($head, HeadStatus::Error, $description, LoopReviewComment::headingOf($head).' '.$description, $this->tokenOf($command, $claim))->withoutRepeatingItsStatus()->onlyWhileCurrent();
    }

    // Derived from the handed-over head and the change as its hand-over recorded it, encoded as a list, so no two heads share a token, every claim of the head shares one, and a listing that spells the change otherwise still finds the comment; the forge then counts only a comment under it that states this limit (issue #5293), so a redelivery finds the comment an earlier try or the previous release posted at that limit, and a claim at another limit gets one comment stating it.
    private function tokenOf(PublishReviewCyclesHandOver $command, ReviewCycleClaim $claim): ReviewToken
    {
        return new ReviewToken('review-cycles-'.hash('sha256', json_encode([$command->project, $claim->change, $command->head], JSON_THROW_ON_ERROR)));
    }
}
