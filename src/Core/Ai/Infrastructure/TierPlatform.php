<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use Closure;
use DateTimeImmutable;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\AiServices;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\EveryKeyRejected;
use Intakt\Core\Ai\Contract\EveryProviderOut;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ProviderOutage;
use Intakt\Core\Ai\Contract\ResolvedModel;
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
use Symfony\Component\Clock\ClockInterface;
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
        private ClockInterface $clock,
    ) {
    }

    // Decided by the configuration, the kept Codex logins, the cooldowns (the account windows and a model's pinned router provider) and the accounts' measured room alone, never by a failed call, because a request that fails on purpose would otherwise let its sender pick the reviewer.
    #[Override]
    public function answering(string $project, Tier $tier, ?string $except = null): ResolvedModel
    {
        if (!$this->resolver->hasSubstitutes($project, $tier)) {
            return $this->ownWithoutSubstitutes($project, $tier, $except);
        }

        $models = $this->inOrderOfPreference($project, $tier);
        $answering = $this->firstFree($models, $except, $this->secondsUntilStart(...));
        $this->recordSwitch($models[0], $answering);

        return $answering;
    }

    #[Override]
    public function couldAnswer(string $project, Tier $tier): array
    {
        if (!$this->resolver->hasSubstitutes($project, $tier)) {
            return [$this->resolver->resolve($project, $tier)];
        }

        $models = $this->inOrderOfPreference($project, $tier);

        try {
            return [$this->firstFree($models, null, $this->secondsUntilFreeOver(...))];
        } catch (EveryProviderOut $out) {
            return $this->freedByAWait($models, $out);
        }
    }

    // Records nothing, because a vendor also reads it after a started call.
    #[Override]
    public function secondsUntilFree(ResolvedModel $model, ?string $except = null): int
    {
        try {
            return $this->secondsUntilFreeOver($this->platformOf($model->provider, $except), $model);
        } catch (EveryAccountCoolingDown $out) {
            return $out->secondsUntilAnAccountIsFree;
        }
    }

    #[Override]
    public function hasUsableAccount(Provider $provider): bool
    {
        return $this->usableOf($this->listedPlatformOf($provider)) instanceof PlatformInterface;
    }

    // Invoked on the provider's own bundle platform because its catalog-based model router and model_catalog already know the configured model.
    #[Override]
    #[NoDiscard('the answer is only in the result')]
    public function invoke(ResolvedModel $model, TierRequest $request): DeferredResult
    {
        return $this->withOutputLimit($model, $request)->invokeOn($this->overUsableAccounts($this->platforms->get($model->provider->value)), $model->model);
    }

    // Reads the kept logins, so a decision asks once and judges everything over the platform it got: a login that goes away in between would otherwise bring in an account without one, which never cools down.
    /**
     * @throws EveryAccountCoolingDown
     */
    private function platformOf(Provider $provider, ?string $except): ?PlatformInterface
    {
        $platform = $this->listedPlatformOf($provider);
        if (!$platform instanceof AccountFailoverPlatform) {
            return $platform;
        }

        return null === $except ? $this->overUsableAccounts($platform) : $platform->usableBeside($except);
    }

    private function listedPlatformOf(Provider $provider): ?PlatformInterface
    {
        return $this->platforms->has($provider->value) ? $this->platforms->get($provider->value) : null;
    }

    private function usableOf(?PlatformInterface $platform): ?PlatformInterface
    {
        return $platform instanceof AccountFailoverPlatform ? $platform->withUsableAccounts() : $platform;
    }

    private function secondsUntilFreeOver(?PlatformInterface $platform, ResolvedModel $model): int
    {
        return $platform instanceof AccountFailoverPlatform ? $platform->secondsUntilFree($model->model) : $this->cooldowns->secondsUntilAnAccountIsFree($model->provider);
    }

    private function withOutputLimit(ResolvedModel $model, TierRequest $request): TierRequest
    {
        if (null === $model->maxOutput || !$model->provider->limitsOutput()) {
            return $request;
        }

        return $request->withDefaults(...[PlatformOptions::MAX_OUTPUT_TOKENS => $model->maxOutput]);
    }

    // Over every account when none is usable, so the call or the review job itself says what is missing.
    private function overUsableAccounts(PlatformInterface $platform): PlatformInterface
    {
        return $this->usableOf($platform) ?? $platform;
    }

    // A tier without substitutes keeps the wait of its one provider, so a reviewer on it waits as before instead of ending blocked, but not for keys that were all rejected, because no wait brings them back.
    private function ownWithoutSubstitutes(string $project, Tier $tier, ?string $except): ResolvedModel
    {
        $own = $this->resolver->resolve($project, $tier);
        $platform = $this->platformOf($own->provider, $except);
        if ($this->isEveryAccountRejected($platform, $own->provider)) {
            throw new EveryKeyRejected($own->provider);
        }

        $readAt = $this->clock->now();
        $wait = $this->secondsUntilStart($platform, $own);
        if (0 < $wait) {
            throw $this->isRateLimited($platform, $own, $readAt) ? EveryAccountCoolingDown::rateLimited($own->provider, $wait) : new EveryAccountCoolingDown($own->provider, $wait);
        }

        return $own;
    }

    // Over the usable accounts only, because one without a login is never rejected and would turn a rejection no wait ends into a wait.
    private function isEveryAccountRejected(?PlatformInterface $platform, Provider $provider): bool
    {
        return $platform instanceof AccountFailoverPlatform ? $platform->isEveryAccountRejected() : $this->cooldowns->isEveryAccountRejected($provider);
    }

    // The own model first, then its pinned fallbacks, then every other substitute in the order listed, because a fallback that serves the same model owes no catch-up.
    /**
     * @return non-empty-list<ResolvedModel>
     */
    private function inOrderOfPreference(string $project, Tier $tier): array
    {
        $own = $this->resolver->configured($project, $tier);
        $substitutes = $this->resolver->substitutes($project, $tier);
        $fallbacks = array_values(array_filter($substitutes, fn (ResolvedModel $model): bool => $this->isPinnedFallbackOfTheOwnModel($own, $model)));
        $others = array_values(array_filter($substitutes, static fn (ResolvedModel $model): bool => !in_array($model, $fallbacks, true)));

        return [$own, ...$fallbacks, ...$others];
    }

    // By ResolvedModel's rule, so the ledger names as a fallback exactly what the selection ranked as one.
    private function isPinnedFallbackOfTheOwnModel(ResolvedModel $own, ResolvedModel $model): bool
    {
        return $model !== $own && $model->isPinnedFallbackOf($own);
    }

    // The provider's own platform reads each account's window together with the model's pinned router provider and ranks the free accounts by measured room (AccountFailoverPlatform) in one read, so a pin that outlasts its account window or a provider whose every account is at its ceiling still keeps the model out, and a window that ends while the platform is built is not kept by an earlier provider-wide read; the account windows alone decide for a platform that cannot tell.
    private function secondsUntilStart(?PlatformInterface $platform, ResolvedModel $model): int
    {
        return $platform instanceof AccountFailoverPlatform ? $platform->secondsUntilStart($model->model) : $this->cooldowns->secondsUntilAnAccountIsFree($model->provider);
    }

    /**
     * @param non-empty-list<ResolvedModel>                   $models
     * @param Closure(?PlatformInterface, ResolvedModel): int $firstWait
     *
     * @throws EveryProviderOut
     */
    private function firstFree(array $models, ?string $except, Closure $firstWait): ResolvedModel
    {
        $outages = [];
        $waits = [];

        foreach ($models as $model) {
            $key = $model->provider->value;
            // A provider is judged once by its first model, except the own provider, which is judged per model because each pin has its own window.
            if (array_key_exists($key, $outages) && $model->provider !== $models[0]->provider) {
                continue;
            }

            $outage = $this->outageOf($model, $except, $waits[$key] ?? $firstWait);
            if (!$outage instanceof ProviderOutage) {
                return $model;
            }

            // A provider judged again records no other refused start, so one selection records at most one per provider.
            $waits[$key] = $this->secondsUntilFreeOver(...);
            $outages[$key] = $this->shorter($outages[$key] ?? null, $outage);
        }

        /** @var non-empty-list<ProviderOutage> $out */
        $out = array_values($outages);

        throw new EveryProviderOut($out);
    }

    // One read of the cooldowns decides both whether the provider answers and the reason it does not, so a cooldown that ends in between never gives a wait of 0 s. Ends blocked even when every substitute is disabled, because the owner named a way around the outage.
    /**
     * @param Closure(?PlatformInterface, ResolvedModel): int $wait
     */
    private function outageOf(ResolvedModel $model, ?string $except, Closure $wait): ?ProviderOutage
    {
        $provider = $model->provider;
        $platform = $this->listedPlatformOf($provider);
        // Read once for the whole decision, because a second read could find other logins (platformOf()).
        $usable = $this->usableOf($platform);
        // A provider whose listed accounts all lack a login counts as disabled, because no wait gives it one, as with missing variables.
        $hasNoUsableAccount = $platform instanceof PlatformInterface && !$usable instanceof PlatformInterface;
        if ($this->resolver->isDisabled($provider) || $hasNoUsableAccount) {
            return ProviderOutage::disabled($provider);
        }

        try {
            $usable = $this->beside($except, $provider, $usable);
        } catch (EveryAccountCoolingDown $out) {
            return ProviderOutage::coolingDown($provider, $out->secondsUntilAnAccountIsFree);
        }

        if ($this->isEveryAccountRejected($usable, $provider)) {
            return ProviderOutage::keysRejected($provider);
        }

        $readAt = $this->clock->now();
        $seconds = $wait($usable, $model);
        if (0 >= $seconds) {
            return null;
        }

        return $this->isRateLimited($usable, $model, $readAt) ? ProviderOutage::rateLimited($provider, $seconds) : ProviderOutage::coolingDown($provider, $seconds);
    }

    // Refused like a provider whose accounts are all out, because the one account left is no account for this call. Over the logins already read, so not through usableBeside().
    /**
     * @throws EveryAccountCoolingDown
     */
    private function beside(?string $except, Provider $provider, ?PlatformInterface $platform): ?PlatformInterface
    {
        return $platform instanceof AccountFailoverPlatform ? $platform->without($except) ?? throw EveryAccountCoolingDown::besideTheRefusedOne($provider) : $platform;
    }

    // Asked after the wait read and only through positive limit marks, so a cause that was never marked reads as an outage, never as a limit (issue #4437); like the wait, through the provider's own platform when it can tell a model's pin. Only windows saved no later than the instant before the wait read count, because a window still running then was running throughout the read and so is what the read saw, while one that ended and was replaced since, even by a limit of the same length, is not.
    private function isRateLimited(?PlatformInterface $platform, ResolvedModel $model, DateTimeImmutable $readAt): bool
    {
        return $platform instanceof AccountFailoverPlatform ? $platform->isEveryAccountLimited($model->model, $readAt) : $this->cooldowns->isEveryAccountLimited($model->provider, $readAt);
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

        if ($answering->provider === $own->provider) {
            $this->logger->info('Model {own} cannot be served right now, so the review goes to the substitute {substitute} on the same provider.', ['own' => $own->model, 'substitute' => $answering->model]);

            return;
        }

        $this->logger->info('Provider {own} is out, so the review goes to the substitute {substitute}.', ['own' => $own->provider->value, 'substitute' => $answering->provider->value]);
    }

    private function isFallbackOfTheOwnModel(ResolvedModel $own, ResolvedModel $model): bool
    {
        return $model !== $own && $model->isTheSameModelAs($own);
    }

    // The shortest wait, because the call may go on as soon as any one of the provider's pins frees; an outage without a wait (keys rejected, disabled) holds for the whole provider, so the latest read wins over a wait read before it and is never hidden behind one.
    private function shorter(?ProviderOutage $kept, ProviderOutage $outage): ProviderOutage
    {
        if (!$kept instanceof ProviderOutage || null === $kept->secondsUntilFree || null === $outage->secondsUntilFree) {
            return $outage;
        }

        return $outage->secondsUntilFree < $kept->secondsUntilFree ? $outage : $kept;
    }

    // Not a provider that is disabled or whose keys were all rejected, because no wait brings it back.
    /**
     * @param non-empty-list<ResolvedModel> $models
     *
     * @return list<ResolvedModel>
     */
    private function freedByAWait(array $models, EveryProviderOut $out): array
    {
        $waiting = array_filter($out->outages, static fn (ProviderOutage $outage): bool => null !== $outage->secondsUntilFree);
        $providers = array_map(static fn (ProviderOutage $outage): Provider => $outage->provider, $waiting);

        return array_values(array_filter($models, static fn (ResolvedModel $model): bool => in_array($model->provider, $providers, true)));
    }
}
