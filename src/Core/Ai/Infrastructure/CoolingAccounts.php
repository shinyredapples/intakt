<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\AccountRanking;
use Intakt\Core\Budget\Contract\LeftOutAccount;
use Intakt\Core\Budget\Contract\LeftOutCause;
use Intakt\Core\Budget\Contract\RankedAccounts;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The accounts of one provider that a call leaves out for a cooldown, apart from AccountFailoverPlatform because the ranking never sees them: startable() drops them before it ranks. Excluded from the container because AccountFailoverPlatform builds one per provider.
#[Exclude]
final readonly class CoolingAccounts
{
    public function __construct(
        private Provider $provider,
        private AccountRanking $ranking,
    ) {
    }

    // The cooling accounts are ranked once per decision, for the wait and the recorded pick alike and never for the send order, so a ceiling that outlasts a cooldown reaches the wait and the ledger never shows another reset than the wait the caller is told.
    /**
     * @param array<string, int> $waits
     */
    public function rankedWith(RankedAccounts $ranked, array $waits): RankedAccounts
    {
        $cooling = $this->coolingOf($waits);

        return [] === $cooling ? $ranked : new RankedAccounts($ranked->inOrder, [...$ranked->leftOut, ...$this->ranking->rank($cooling)->leftOut]);
    }

    // The pick also names each account this call drops for a cooldown, because the ranking saw only the rest and the owner must see why every account was not used. It takes the decision rankedWith() built instead of ranking again, because a reading that changes between two rankings would record one reset and wait for another.
    /**
     * @param array<string, int>               $waits
     * @param array<string, DateTimeImmutable> $readAt
     */
    public function pickOf(RankedAccounts $decision, array $waits, array $readAt): RankedAccounts
    {
        $kept = [];
        $held = [];
        foreach ($decision->leftOut as $left) {
            if (0 < ($waits[$left->account->name] ?? 0)) {
                $held[$left->account->name] = $left;
            } else {
                $kept[] = $left;
            }
        }

        $cooling = [];
        foreach ($waits as $name => $wait) {
            if (0 < $wait) {
                $cooling[] = $this->holdWhileCooling(new Account($this->provider, $name), $readAt[$name]->modify(sprintf('+%d seconds', $wait)), $held[$name] ?? null);
            }
        }

        return new RankedAccounts($decision->inOrder, [...$kept, ...$cooling]);
    }

    /**
     * @param array<string, int> $waits
     *
     * @return list<Account>
     */
    private function coolingOf(array $waits): array
    {
        $names = array_keys(array_filter($waits, static fn (int $wait): bool => 0 < $wait));

        return array_map(fn (string $name): Account => new Account($this->provider, $name), $names);
    }

    // The hold that ends last names the cause, an unknown end counting as last, because the account starts again only once both have ended and the owner must see the one that sets the reset.
    private function holdWhileCooling(Account $account, DateTimeImmutable $cooledUntil, ?LeftOutAccount $held): LeftOutAccount
    {
        if ($held instanceof LeftOutAccount && (!$held->resetsAt instanceof DateTimeImmutable || $held->resetsAt > $cooledUntil)) {
            return $held;
        }

        return new LeftOutAccount($account, LeftOutCause::CoolingDown, $cooledUntil);
    }
}
