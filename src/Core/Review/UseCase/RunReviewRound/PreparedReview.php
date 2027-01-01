<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Review\Contract\ProtectedPart;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Plugin\Vendor\Contract\VendorReview;

// What a reviewer is asked, beside the review a clean merge of main keeps, because the answer then gives only the class of the protected part.
final readonly class PreparedReview
{
    public function __construct(
        public RoundReviewer $reviewer,
        public ReviewRequest $request,
        public ?VendorReview $kept,
    ) {
    }

    // The kept review when it needs no answer, because only a protected part gets a class.
    public function keptWithoutAnAnswer(): ?VendorReview
    {
        return $this->request->brief->protected instanceof ProtectedPart ? null : $this->kept;
    }

    // The vote and the findings as kept and the class as answered. The kept review's substitute first, because that vote is the one a catch-up review has to check.
    public function keptWithTheClassOf(VendorReview $answered): ?VendorReview
    {
        $owing = $this->kept?->substitute instanceof Provider ? $this->kept : $answered;

        return $this->kept instanceof VendorReview ? $owing->withVerdict($this->kept->verdict->withClassOf($answered->verdict)) : null;
    }
}
