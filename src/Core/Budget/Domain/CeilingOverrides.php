<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Domain;

use Intakt\Core\Ai\Contract\Account;

interface CeilingOverrides
{
    public function place(CeilingOverrideRecord $override): void;

    // Only a window whose newest override has not expired appears, so the caller falls back to configuration for the rest; every window is judged at one moment, so one call never mixes two instants.
    /**
     * @return array<string, ActiveCeiling>
     */
    public function activeFor(Account $account): array;
}
