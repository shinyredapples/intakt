<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Intakt\Plugin\Vendor\Contract\NoProviderLeft;
use Intakt\Plugin\Vendor\Contract\ProviderRateLimited;
use Intakt\Plugin\Vendor\Contract\VendorReview;

// Ends a reviewer without an answer of its own. With the review a clean merge of main keeps where there is one, because that vote stands whatever became of the call for the class, while a missing class sends a protected head to the owner.
final readonly class EndedReviews
{
    public function __construct(
        private ReviewerVerdicts $verdicts,
        private ReviewerLeases $leases,
        private ReviewerLimits $limits = new ReviewerLimits(),
    ) {
    }

    // True when the kept review needs no call, because only a protected part gets a class.
    public function keptWithoutACall(PreparedReview $prepared): bool
    {
        return $this->isStored($prepared, $prepared->keptWithoutAnAnswer());
    }

    // A rate limit still hands a merged head's reviewer back, because the class can be had after the wait.
    public function atTheLimit(PreparedReview $prepared, ProviderRateLimited|NoProviderLeft $limited): void
    {
        if ($limited instanceof ProviderRateLimited || !$this->isStored($prepared, $prepared->kept)) {
            $this->limits->end($this->leases, $prepared->reviewer, $limited);
        }
    }

    public function failed(PreparedReview $prepared, string $failure, ?string $cause = null): void
    {
        if (!$this->isStored($prepared, $prepared->kept)) {
            $this->leases->recordFailure($prepared->reviewer, $failure, $cause);
        }
    }

    private function isStored(PreparedReview $prepared, ?VendorReview $kept): bool
    {
        if (!$kept instanceof VendorReview) {
            return false;
        }

        $this->verdicts->store($prepared->reviewer, PendingVerdict::of($prepared->reviewer, $kept));

        return true;
    }
}
