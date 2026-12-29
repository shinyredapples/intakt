<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Contract;

use NoDiscard;
use Symfony\AI\Platform\Result\DeferredResult;

interface TierInvoker
{
    // The tier's own model while its provider is enabled and has a free account, else its first substitute that does. Judged without $except, an account key, because a model free only on an account the call may not go to would hide a pinned fallback that another account can serve.
    /**
     * @throws TierResolutionFailure
     * @throws EveryKeyRejected
     * @throws EveryAccountCoolingDown
     * @throws EveryProviderOut
     */
    public function answering(string $project, Tier $tier, ?string $except = null): ResolvedModel;

    // For a look that starts no call, so it records no refused start and logs no switch: the model answering() would give now, or, while none is free, every model whose provider only waits, because any of them may be the one that answers then. A tier without substitutes always gives its own.
    /**
     * @return list<ResolvedModel>
     *
     * @throws TierResolutionFailure
     */
    public function couldAnswer(string $project, Tier $tier): array;

    // Zero when a call of the model can go out at once; read with the router provider it pins, so a 429 that cooled only the pin is waited for like a cooled account. Never over $except, an account key, because a call with an AccountChoice may not go there; the longest cooldown when no other account is left.
    public function secondsUntilFree(ResolvedModel $model, ?string $except = null): int;

    // False while a provider is not set up or none of its listed accounts has a login. Apart from secondsUntilFree(), because a live call then goes out all the same to say what is missing, while a catch-up can wait for the login.
    public function hasUsableAccount(Provider $provider): bool;

    #[NoDiscard('the answer is only in the result')]
    public function invoke(ResolvedModel $model, TierRequest $request): DeferredResult;
}
