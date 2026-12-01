<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\PinnedProvider;
use Intakt\Core\Ai\Contract\PinnedProviderCooldowns;
use Intakt\Core\Ai\Contract\Provider;
use Symfony\AI\Platform\Model;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The one per-account read that both AccountFailoverPlatform's calls and TierPlatform's selection decide by, so the two can never disagree (issue #2860); excluded from the container because each AccountFailoverPlatform builds its own over its accounts.
#[Exclude]
final readonly class ModelWaits
{
    /**
     * @param list<string> $accounts
     */
    public function __construct(
        private Provider $provider,
        private array $accounts,
        private AccountCooldowns $cooldowns,
        private PinnedProviderCooldowns $pinnedCooldowns,
    ) {
    }

    // By PinnedProvider's parse, so a pin is read one way (`deepinfra` in `moonshotai/Kimi-K3.1-Pro:deepinfra`).
    public function routerProviderOf(string|Model $model): ?string
    {
        return PinnedProvider::pinnedBy($model instanceof Model ? $model->getName() : $model);
    }

    // When each held account's later hold ends, by one read of each hold: the store's own end says both that it holds and until when, so no second read can disagree with it and no wait is added to a later clock read (issue #2861). A free account has no entry.
    public function withEnds(?string $routerProvider): AccountWaits
    {
        $ends = [];
        foreach ($this->accounts as $name) {
            $account = new Account($this->provider, $name);
            $own = $this->cooldowns->freeAt($account);
            $pinned = null === $routerProvider ? null : $this->pinnedCooldowns->freeAt(new PinnedProvider($account, $routerProvider));
            $end = $own instanceof DateTimeImmutable && $pinned instanceof DateTimeImmutable ? max($own, $pinned) : $own ?? $pinned;
            if ($end instanceof DateTimeImmutable) {
                $ends[$name] = $end;
            }
        }

        return new AccountWaits($ends);
    }

    // One account's wait, so AccountPlatform can check every account again right before it sends, the first free one too, since the scan that found it free goes on reading the others (issue #2860).
    public function ofAccount(Account $account, ?string $routerProvider): int
    {
        $own = $this->cooldowns->secondsUntilFree($account);

        return null === $routerProvider ? $own : max($own, $this->pinnedCooldowns->secondsUntilFree(new PinnedProvider($account, $routerProvider)));
    }
}
