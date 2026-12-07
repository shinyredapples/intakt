<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\EveryProviderOut;
use Intakt\Core\Ai\Contract\ProviderOutage;
use Intakt\Core\Review\Contract\SampleChange;
use Throwable;

// Reads the cause only through the positive limit marks, never through message text, because a limit and a transient failure read the same.
final readonly class ReviewerLimits
{
    // A real project keeps its queued retry, because only the demo has a visitor waiting on a screen.
    public function failsFastFor(string $project): bool
    {
        return SampleChange::PROJECT === $project;
    }

    // False when no mark is found, so a residual edge case errs toward the outage block and never toward a failure.
    public function isEveryProviderLimited(Throwable $limited): bool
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

    // A disabled provider or a rejected key has no wait, and it adds no outage of its own beside a limited one.
    /**
     * @param non-empty-list<ProviderOutage> $outages
     */
    private function areLimitedOrUnusable(array $outages): bool
    {
        $limited = array_filter($outages, static fn (ProviderOutage $outage): bool => $outage->isRateLimited);
        $unusable = array_filter($outages, static fn (ProviderOutage $outage): bool => null === $outage->secondsUntilFree);

        return [] !== $limited && count($limited) + count($unusable) === count($outages);
    }
}
