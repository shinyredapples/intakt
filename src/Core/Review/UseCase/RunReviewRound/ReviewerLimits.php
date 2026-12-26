<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\EveryProviderOut;
use Intakt\Core\Ai\Contract\ProviderOutage;
use Intakt\Core\Review\Contract\DemoProviderBusy;
use Intakt\Core\Review\Contract\SampleChange;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Plugin\Vendor\Contract\NoProviderLeft;
use Intakt\Plugin\Vendor\Contract\ProviderFailedTransiently;
use Intakt\Plugin\Vendor\Contract\ProviderRateLimited;
use Intakt\Plugin\Vendor\Contract\VendorAccountBusy;
use Intakt\Plugin\Vendor\Contract\VendorAccountOut;
use Throwable;

// Reads the cause only through the positive limit marks, never through message text, because a limit and a transient failure read the same.
final readonly class ReviewerLimits
{
    public const string UNMARKED_OUTAGE = 'The provider failed the call and showed no rate limit.';

    // A demo reviewer ends at once, because a visitor must not wait minutes for a retry; a real project is handed back and retried after the provider's reset.
    public function end(ReviewerLeases $leases, RoundReviewer $reviewer, ProviderRateLimited|NoProviderLeft $ended): void
    {
        match ($this->endOf($reviewer->round()->project(), $ended)) {
            ReviewerEnd::Failed => $leases->recordFailure($reviewer, DemoProviderBusy::REASON),
            ReviewerEnd::Blocked => $leases->recordOutage($reviewer, $this->outageOf($ended)),
            ReviewerEnd::Retry => $this->handBackToRetry($leases, $reviewer, $ended),
        };
    }

    public function handBackFrom(ReviewerLeases $leases, RoundReviewer $reviewer, VendorAccountBusy|VendorAccountOut $account): never
    {
        $leases->handBack($reviewer);

        throw $account instanceof VendorAccountBusy ? ReviewerRateLimited::after(null) : ReviewerMovesToAnotherAccount::now();
    }

    // A real project keeps its queued retry, because only the demo has a visitor waiting on a screen.
    private function endOf(string $project, ProviderRateLimited|NoProviderLeft $ended): ReviewerEnd
    {
        if (SampleChange::PROJECT !== $project) {
            return $ended instanceof ProviderRateLimited ? ReviewerEnd::Retry : ReviewerEnd::Blocked;
        }

        return $this->isEveryProviderLimited($ended) ? ReviewerEnd::Failed : ReviewerEnd::Blocked;
    }

    // False when no mark is found, so a residual edge case errs toward the outage block and never toward a failure.
    private function isEveryProviderLimited(Throwable $limited): bool
    {
        for ($cause = $limited; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
            if ($cause instanceof EveryAccountCoolingDown) {
                return $cause->isRateLimited;
            }

            if ($cause instanceof EveryProviderOut) {
                return $this->areLimitedOrUnusable($cause->outages);
            }
        }

        return false;
    }

    // A disabled provider or a rejected key has no wait, so it is no outage of its own beside a limited one.
    /**
     * @param non-empty-list<ProviderOutage> $outages
     */
    private function areLimitedOrUnusable(array $outages): bool
    {
        $limited = array_filter($outages, static fn (ProviderOutage $outage): bool => $outage->isRateLimited);
        $unusable = array_filter($outages, static fn (ProviderOutage $outage): bool => null === $outage->secondsUntilFree);

        return [] !== $limited && count($limited) + count($unusable) === count($outages);
    }

    // The cooldown's own words for a blocked demo reviewer, because ProviderRateLimited's sentence names a limit the cause did not show.
    private function outageOf(ProviderRateLimited|NoProviderLeft $ended): string
    {
        if ($ended instanceof NoProviderLeft) {
            return $ended->getMessage();
        }

        for ($cause = $ended->getPrevious(); $cause instanceof Throwable; $cause = $cause->getPrevious()) {
            if ($cause instanceof EveryAccountCoolingDown || $cause instanceof EveryProviderOut || $cause instanceof ProviderFailedTransiently) {
                return $cause->getMessage();
            }
        }

        return self::UNMARKED_OUTAGE;
    }

    private function handBackToRetry(ReviewerLeases $leases, RoundReviewer $reviewer, ProviderRateLimited|NoProviderLeft $ended): never
    {
        $leases->handBack($reviewer);

        throw ReviewerRateLimited::after($ended instanceof ProviderRateLimited ? $ended->retryAfterSeconds : null);
    }
}
