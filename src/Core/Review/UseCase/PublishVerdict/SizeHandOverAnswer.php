<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Review\Contract\PublishSizeHandOver;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Intakt\Plugin\Forge\Contract\ReviewToken;

final readonly class SizeHandOverAnswer
{
    // Fixed wording without a negation, because the calling loop matches it (issue #5933).
    private const string MEASURED = 'Change over the review size limit (%d of %d characters); handed over to the Maintainer';
    private const string TOO_LARGE_TO_READ = 'Change over the review size limit (too large to read); handed over to the Maintainer';

    // Without repeating its status, so a redelivery writes only what the head does not show yet; only while the change stands at the head, so a push between the hand-over and the post publishes nothing.
    public function of(PublishSizeHandOver $command, SizeHandOverClaim $claim): PublishedVerdict
    {
        $head = new CommitId($command->head);
        $description = null === $claim->characters ? self::TOO_LARGE_TO_READ : sprintf(self::MEASURED, $claim->characters, $claim->limit);

        return new PublishedVerdict($head, HeadStatus::Error, $description, LoopReviewComment::headingOf($head).' '.$description, $this->tokenOf($command, $claim))->withoutRepeatingItsStatus()->onlyWhileCurrent();
    }

    // Encoded as a list, so no two heads share a token; a name of its own, so the comment of a cycle hand-over of the same head is never taken for this one.
    private function tokenOf(PublishSizeHandOver $command, SizeHandOverClaim $claim): ReviewToken
    {
        return new ReviewToken('size-hand-over-'.hash('sha256', json_encode([$command->project, $claim->change, $command->head], JSON_THROW_ON_ERROR)));
    }
}
