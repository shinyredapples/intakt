<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunCatchUp;

use Intakt\Core\Ai\Contract\Account;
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

        return $this->isOfTheFailedVendor($own, $attempt) && array_any($same, fn (ResolvedModel $model): bool => $this->isFree($model, $attempt)) ? $own : null;
    }

    // Asked for a retry alone, because the owner can map the tier to another vendor between two runs, where every account passes the exclusion though the retry is owed on the vendor that failed; it waits until the tier is mapped back.
    private function isOfTheFailedVendor(ResolvedModel $own, CatchUpAttempt $attempt): bool
    {
        return null === $attempt->except || Account::providerOfKey($attempt->except) === $own->provider;
    }

    // Beside the refused account, because the selection of the call leaves it out too and then takes the first model another account can serve. Never without a login, because the run would fail at once and spend an attempt.
    private function isFree(ResolvedModel $model, CatchUpAttempt $attempt): bool
    {
        return !$this->resolver->isDisabled($model->provider) && $this->tiers->hasUsableAccount($model->provider) && 0 === $this->tiers->secondsUntilFree($model, $attempt->except);
    }
}
