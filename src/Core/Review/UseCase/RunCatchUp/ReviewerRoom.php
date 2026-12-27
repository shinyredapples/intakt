<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunCatchUp;

use Intakt\Core\Ai\Contract\ResolvedModel;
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
    public function freeModelFor(CatchUpAttempt $attempt): ?ResolvedModel
    {
        $due = $attempt->due;

        try {
            $own = $this->resolver->configured($due->project, $due->tier);
            $same = [$own, ...array_filter($this->resolver->substitutes($due->project, $due->tier), static fn (ResolvedModel $model): bool => $model->isPinnedFallbackOf($own))];
        } catch (TierResolutionFailure) {
            return null;
        }

        // The model the call will be sent for, judged first over every account, because the selection knows of no refused account.
        $answering = array_find($same, $this->isFree(...));

        return $answering instanceof ResolvedModel && 0 === $this->tiers->secondsUntilFree($answering, $attempt->except) ? $own : null;
    }

    private function isFree(ResolvedModel $model): bool
    {
        return !$this->resolver->isDisabled($model->provider) && 0 === $this->tiers->secondsUntilFree($model);
    }
}
