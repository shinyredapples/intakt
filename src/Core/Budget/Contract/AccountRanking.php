<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

use Intakt\Core\Ai\Contract\Account;
use NoDiscard;

// Run at every job start over the accounts the job's role may use, and the list is in the owner's order because that order is the last tie-break. The caller hands in the accounts of a tier it already resolved (one provider's accounts, which share one model), because the ranking itself knows no tiers.
interface AccountRanking
{
    /**
     * @param list<Account> $accounts
     */
    #[NoDiscard]
    public function rank(array $accounts): RankedAccounts;

    // Apart from rank(), because a replay ranks only to print the outcome and must record nothing.
    public function record(RankedAccounts $ranked): void;

    // Apart from record(), because a hand-off happens after the pick, when a call leaves the account the pick named for the next ranked one of the same provider.
    public function recordHandOff(AccountHandOff $handOff): void;
}
