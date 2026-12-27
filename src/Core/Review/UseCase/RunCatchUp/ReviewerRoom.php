<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunCatchUp;

use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierInvoker;
use Intakt\Core\Ai\Contract\TierResolutionFailure;
use Intakt\Core\Ai\Contract\TierResolver;

final readonly class ReviewerRoom
{
    public function __construct(
        private TierResolver $resolver,
        private TierInvoker $tiers,
    ) {
    }

    // The reviewer's own model once an account can serve it, else null. A pinned fallback counts too, because it is the same model; a substitute never does. Read before the change is checked out, because a wait can last days and every look would otherwise clone it for nothing.
    public function freeModelOf(string $project, Tier $tier): ?ResolvedModel
    {
        try {
            $own = $this->resolver->configured($project, $tier);
            $same = [$own, ...array_filter($this->resolver->substitutes($project, $tier), static fn (ResolvedModel $model): bool => $model->isPinnedFallbackOf($own))];
        } catch (TierResolutionFailure) {
            return null;
        }

        return array_any($same, $this->isFree(...)) ? $own : null;
    }

    private function isFree(ResolvedModel $model): bool
    {
        return !$this->resolver->isDisabled($model->provider) && 0 === $this->tiers->secondsUntilFree($model);
    }
}
