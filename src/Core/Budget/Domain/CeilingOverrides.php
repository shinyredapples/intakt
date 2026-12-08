<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Domain;

use Intakt\Core\Ai\Contract\Account;

interface CeilingOverrides
{
    public function place(CeilingOverrideRecord $override): void;

    /**
     * @return array<string, float> the ceiling in effect now, by window value, only for a window the owner overrode and whose override has not expired
     */
    public function activeFor(Account $account): array;
}
