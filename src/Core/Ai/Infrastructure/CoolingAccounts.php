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

// The accounts of one provider that a call leaves out for a cooldown, apart from AccountFailoverPlatform because the ranking knows no cooldowns. Excluded from the container because AccountFailoverPlatform builds one per provider.
#[Exclude]
final readonly class CoolingAccounts
{
    public function __construct(
        private Provider $provider,
        private AccountRanking $ranking,
    ) {
    }

    // Every account is ranked once per decision, for the send order, the wait and the recorded pick alike, so a ceiling that outlasts a cooldown reaches each wait and the ledger never shows another reset than the wait the caller is told. A cooling account is dropped from the send order, because the ranking reads measured room and holds but not this provider's cooldowns.
    /**
     * @param list<string> $accounts
     */
    public function rankedWith(array $accounts, AccountWaits $read): RankedAccounts
    {
        $ranked = $this->ranking->rank(array_map(fn (string $name): Account => new Account($this->provider, $name), $accounts));

        return new RankedAccounts(array_values(array_filter($ranked->inOrder, static fn (Account $account): bool => !isset($read->ends[$account->name]))), $ranked->leftOut);
    }

    // The pick also names each account this call drops for a cooldown, because the ranking knows no cooldowns and the owner must see why every account was not used. It takes the decision rankedWith() built instead of ranking again, because a reading that changes between two rankings would record one reset and wait for another.
    public function pickOf(RankedAccounts $decision, AccountWaits $read): RankedAccounts
    {
        $kept = [];
        $held = [];
        foreach ($decision->leftOut as $left) {
            if (isset($read->ends[$left->account->name])) {
                $held[$left->account->name] = $left;
            } else {
                $kept[] = $left;
            }
        }

        $cooling = [];
        foreach ($read->ends as $name => $end) {
            $cooling[] = $this->holdWhileCooling(new Account($this->provider, $name), $end, $held[$name] ?? null);
        }

        return new RankedAccounts($decision->inOrder, [...$kept, ...$cooling]);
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
