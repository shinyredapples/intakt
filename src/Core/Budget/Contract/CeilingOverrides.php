<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

use Intakt\Core\Ai\Contract\Account;

interface CeilingOverrides
{
    // The percent the owner set for this account and window while it is ahead of the clock, null when none is, so the configured ceiling stands.
    public function of(Account $account, UsageWindow $window): ?float;
}
