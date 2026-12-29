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

    // Every account is ranked once per decision, so the ledger shows the wait the caller is told. A cooling account is dropped from the send order, because the ranking reads measured room and holds but not this provider's cooldowns.
    /**
     * @param list<string> $accounts
     */
    public function rankedWith(array $accounts, AccountWaits $read): RankedAccounts
    {
        $ranked = $this->ranking->rank(array_map(fn (string $name): Account => new Account($this->provider, $name), $accounts));

        return new RankedAccounts(array_values(array_filter($ranked->inOrder, static fn (Account $account): bool => !isset($read->ends[$account->name]))), $ranked->leftOut);
    }

    // The pick also names each account this call drops for a cooldown, because the owner must see why every account was not used. It takes rankedWith()'s decision, because a second ranking could record one reset and wait for another.
    public function pickOf(RankedAccounts $decision, AccountWaits $read): RankedAccounts
    {
        return self::withCooldowns($decision, array_map(fn (string $name, DateTimeImmutable $end): LeftOutAccount => new LeftOutAccount(new Account($this->provider, $name), LeftOutCause::CoolingDown, $end), array_keys($read->ends), array_values($read->ends)));
    }

    // Apart from one provider's names, because a login picked among several providers can meet two accounts of the same name.
    /**
     * @param list<LeftOutAccount> $cooling
     */
    public static function withCooldowns(RankedAccounts $decision, array $cooling): RankedAccounts
    {
        $coolingKeys = array_map(static fn (LeftOutAccount $left): string => $left->account->key(), $cooling);
        $kept = [];
        $held = [];
        foreach ($decision->leftOut as $left) {
            $key = $left->account->key();
            if (in_array($key, $coolingKeys, true)) {
                $held[$key] = $left;
            } else {
                $kept[] = $left;
            }
        }

        return new RankedAccounts($decision->inOrder, [...$kept, ...array_map(static fn (LeftOutAccount $left): LeftOutAccount => self::laterOf($left, $held[$left->account->key()] ?? null), $cooling)]);
    }

    // The hold that ends last names the cause, an unknown end counting as last, because the account starts again only once both have ended and the owner must see the one that sets the reset.
    private static function laterOf(LeftOutAccount $cooling, ?LeftOutAccount $held): LeftOutAccount
    {
        return $held instanceof LeftOutAccount && (!$held->resetsAt instanceof DateTimeImmutable || $held->resetsAt > $cooling->resetsAt) ? $held : $cooling;
    }
}
