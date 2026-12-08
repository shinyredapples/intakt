<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

use Intakt\Core\Ai\Contract\Account;

// A share is a fraction of the account's weekly window, so 0.05 is a build that used 5% of that week.
interface WeeklyBuildShares
{
    /**
     * @throws WeeklyShareOutOfRange
     */
    public function record(Account $account, float $share): void;

    public function medianShareOf(Account $account): ?float;
}
