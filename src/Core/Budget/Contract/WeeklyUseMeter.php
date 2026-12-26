<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

use Intakt\Core\Ai\Contract\Account;

// Null is an unknown share, never a zero, because a zero counts toward the median of the builds that were measured.
interface WeeklyUseMeter
{
    public function startOf(Account $account): ?WeeklyUseStart;

    public function shareSince(WeeklyUseStart $start): ?float;
}
