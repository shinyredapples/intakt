<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

use Intakt\Core\Ai\Contract\Account;
use NoDiscard;

// Run at every job start over the accounts the job's role may use, and the order of the list is the last tie-break: the owner's order within a provider, and for accounts of several providers the cheapest fitting tier first. The caller resolves the tiers and puts the list in that order, because the ranking itself knows no tiers.
interface AccountRanking
{
    /**
     * @param list<Account> $accounts
     */
    #[NoDiscard]
    public function rank(array $accounts): RankedAccounts;

    // Apart from rank(), because a replay ranks only to print the outcome and must record nothing.
    public function record(RankedAccounts $ranked): void;
}
