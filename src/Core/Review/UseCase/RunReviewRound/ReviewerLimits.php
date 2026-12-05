<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Review\Contract\DemoProviderBusy;
use Intakt\Core\Review\Contract\SampleChange;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Plugin\Vendor\Contract\NoProviderLeft;
use Intakt\Plugin\Vendor\Contract\ProviderRateLimited;

// Only the demo stops for a provider's limit, because its caller waits at a terminal for the answer; a real project keeps its wait, and so does the demo for a transient failure, because that is no provider's limit.
final readonly class ReviewerLimits
{
    public function __construct(private ReviewerLeases $leases)
    {
    }

    public function waitOrStopTheDemo(RoundReviewer $reviewer, ProviderRateLimited $limited): void
    {
        if ($this->isOfTheDemo($reviewer) && !$limited->followsATransientFailure()) {
            $this->leases->recordFailure($reviewer, DemoProviderBusy::class);

            return;
        }

        $this->leases->handBack($reviewer);

        throw ReviewerRateLimited::after($limited->retryAfterSeconds);
    }

    public function blockOrStopTheDemo(RoundReviewer $reviewer, NoProviderLeft $outage): void
    {
        if ($this->isOfTheDemo($reviewer) && $outage->isEveryProviderCoolingDown()) {
            $this->leases->recordFailure($reviewer, DemoProviderBusy::class);

            return;
        }

        $this->leases->recordOutage($reviewer, $outage->getMessage());
    }

    private function isOfTheDemo(RoundReviewer $reviewer): bool
    {
        return SampleChange::PROJECT === $reviewer->round()->project();
    }
}
