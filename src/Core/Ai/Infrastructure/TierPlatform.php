<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use Closure;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\AiServices;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\EveryKeyRejected;
use Intakt\Core\Ai\Contract\EveryProviderOut;
use Intakt\Core\Ai\Contract\PinnedProvider;
use Intakt\Core\Ai\Contract\ProviderOutage;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\RouterPolicy;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierInvoker;
use Intakt\Core\Ai\Contract\TierRequest;
use Intakt\Core\Ai\Contract\TierResolver;
use NoDiscard;
use Override;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\PlatformOptions;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ServiceProviderInterface;

final readonly class TierPlatform implements TierInvoker
{
    /**
     * @param ServiceProviderInterface<PlatformInterface> $platforms
     */
    public function __construct(
        private TierResolver $resolver,
        #[Autowire(service: AiServices::PROVIDER_PLATFORMS)]
        private ServiceProviderInterface $platforms,
        private AccountCooldowns $cooldowns,
        private LoggerInterface $logger,
    ) {
    }

    // Decided by the configuration, the cooldowns (the account windows and a model's pinned router provider) and the accounts' measured room alone, never by a failed call, because a request that fails on purpose would otherwise let its sender pick the reviewer.
    #[Override]
    public function answering(string $project, Tier $tier): ResolvedModel
    {
        if (!$this->resolver->hasSubstitutes($project, $tier)) {
            return $this->ownWithoutSubstitutes($project, $tier);
        }

        $own = $this->resolver->configured($project, $tier);
        $outages = [];

        foreach ($this->inOrderOfPreference($own, $this->resolver->substitutes($project, $tier)) as $model) {
            $key = $model->provider->value;
            if (array_key_exists($key, $outages) && $model->provider !== $own->provider) {
                continue;
            }

            $outage = $this->outageOf($model, $this->waitRead($outages, $key));
            if (!$outage instanceof ProviderOutage) {
                $this->recordSwitch($own, $model);

                return $model;
            }

            $outages[$key] = $this->shorter($outages[$key] ?? null, $outage);
        }

        /** @var non-empty-list<ProviderOutage> $out */
        $out = array_values($outages);

        throw new EveryProviderOut($out);
    }

    // The provider's own platform reads each account's window together with the model's pinned router provider and ranks the free accounts by measured room (AccountFailoverPlatform) in one read, so a pin that outlasts its account window or a provider whose every account is at its ceiling still keeps the model out, and a window that ends while the platform is built is not kept by an earlier provider-wide read; the account windows alone decide for a platform that cannot tell.
    #[Override]
    public function secondsUntilFree(ResolvedModel $model): int
    {
        $platform = $this->platforms->has($model->provider->value) ? $this->platforms->get($model->provider->value) : null;

        return $platform instanceof AccountFailoverPlatform ? $platform->secondsUntilFree($model->model) : $this->cooldowns->secondsUntilAnAccountIsFree($model->provider);
    }

    // Invoked on the provider's own bundle platform because its catalog-based model router and model_catalog already know the configured model.
    #[Override]
    #[NoDiscard('the answer is only in the result')]
    public function invoke(ResolvedModel $model, TierRequest $request): DeferredResult
    {
        return $this->withOutputLimit($model, $request)->invokeOn($this->platforms->get($model->provider->value), $model->model);
    }

    // A tier without substitutes keeps the wait of its one provider, so a reviewer on it waits as before instead of ending blocked, but not for keys that were all rejected, because no wait brings them back.
    private function ownWithoutSubstitutes(string $project, Tier $tier): ResolvedModel
    {
        $own = $this->resolver->resolve($project, $tier);
        if ($this->cooldowns->isEveryAccountRejected($own->provider)) {
            throw new EveryKeyRejected($own->provider);
        }

        $wait = $this->secondsUntilStart($own);
        if (0 < $wait) {
            throw new EveryAccountCoolingDown($own->provider, $wait);
        }

        return $own;
    }

    // The own model first, then its pinned fallbacks (same model on the own provider, another router provider), then every other substitute in the order listed, because a fallback that serves the same model owes no catch-up and a free one beats a substitute listed earlier. An unpinned alias keeps its listed place, because the router may send it to the very provider whose pin cools.
    /**
     * @param list<ResolvedModel> $substitutes
     *
     * @return list<ResolvedModel>
     */
    private function inOrderOfPreference(ResolvedModel $own, array $substitutes): array
    {
        $fallbacks = array_values(array_filter($substitutes, fn (ResolvedModel $model): bool => $this->isPinnedFallbackOfTheOwnModel($own, $model)));
        $others = array_values(array_filter($substitutes, static fn (ResolvedModel $model): bool => !in_array($model, $fallbacks, true)));

        return [$own, ...$fallbacks, ...$others];
    }

    // Only a fallback that names another router provider moves up; a routing policy (`:fastest`) keeps its listed place, because the router may send it to the provider whose pin cools.
    private function isPinnedFallbackOfTheOwnModel(ResolvedModel $own, ResolvedModel $model): bool
    {
        $pinned = PinnedProvider::parts($model->model)[1] ?? null;

        return null !== $pinned && !RouterPolicy::isNamedBy($pinned) && $pinned !== (PinnedProvider::parts($own->model)[1] ?? null) && $this->isFallbackOfTheOwnModel($own, $model);
    }

    // Another model on the own provider is a substitute. A provider is judged once by its first model, except the own provider, which is judged per model because each pin has its own window.
    private function isFallbackOfTheOwnModel(ResolvedModel $own, ResolvedModel $model): bool
    {
        return $model !== $own && $model->isTheSameModelAs($own);
    }

    private function withOutputLimit(ResolvedModel $model, TierRequest $request): TierRequest
    {
        if (null === $model->maxOutput || !$model->provider->limitsOutput()) {
            return $request;
        }

        return $request->withDefaults(...[PlatformOptions::MAX_OUTPUT_TOKENS => $model->maxOutput]);
    }

    // A provider judged again (the own provider, per model, because each pin has its own window) reads its wait without recording another refused start, so one selection records at most one refused start per provider.
    /**
     * @param array<string, ProviderOutage> $outages
     *
     * @return Closure(ResolvedModel): int
     */
    private function waitRead(array $outages, string $key): Closure
    {
        return array_key_exists($key, $outages) ? $this->secondsUntilFree(...) : $this->secondsUntilStart(...);
    }

    // One read of the cooldowns decides both whether the provider answers and the reason it does not, so a cooldown that ends in between never gives a wait of 0 s. Ends blocked even when every substitute is disabled, because the owner named a way around the outage.
    /**
     * @param Closure(ResolvedModel): int $wait
     */
    private function outageOf(ResolvedModel $model, Closure $wait): ?ProviderOutage
    {
        $provider = $model->provider;
        if ($this->resolver->isDisabled($provider)) {
            return ProviderOutage::disabled($provider);
        }

        if ($this->cooldowns->isEveryAccountRejected($provider)) {
            return ProviderOutage::keysRejected($provider);
        }

        $seconds = $wait($model);

        return 0 < $seconds ? ProviderOutage::coolingDown($provider, $seconds) : null;
    }

    // A read of its own, because a refused start is recorded only right before a start (AccountFailoverPlatform::secondsUntilStart()), never by the plain read a vendor makes after a started call.
    private function secondsUntilStart(ResolvedModel $model): int
    {
        $platform = $this->platforms->has($model->provider->value) ? $this->platforms->get($model->provider->value) : null;

        return $platform instanceof AccountFailoverPlatform ? $platform->secondsUntilStart($model->model) : $this->cooldowns->secondsUntilAnAccountIsFree($model->provider);
    }

    private function recordSwitch(ResolvedModel $own, ResolvedModel $answering): void
    {
        if ($answering === $own) {
            return;
        }

        if ($this->isFallbackOfTheOwnModel($own, $answering)) {
            $this->logger->info('Model {own} cannot be served right now, so the review goes to {fallback} on the same provider.', ['own' => $own->model, 'fallback' => $answering->model]);

            return;
        }

        $this->logger->info('Provider {own} is out, so the review goes to the substitute {substitute}.', ['own' => $own->provider->value, 'substitute' => $answering->provider === $own->provider ? $answering->model : $answering->provider->value]);
    }

    // The shortest wait, because the call may go on as soon as any one of the provider's pins frees.
    private function shorter(?ProviderOutage $kept, ProviderOutage $outage): ProviderOutage
    {
        if (!$kept instanceof ProviderOutage || null === $kept->secondsUntilFree || null === $outage->secondsUntilFree) {
            return $kept ?? $outage;
        }

        return $outage->secondsUntilFree < $kept->secondsUntilFree ? $outage : $kept;
    }
}
