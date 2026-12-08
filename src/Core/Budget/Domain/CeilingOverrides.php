<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Domain;

use Intakt\Core\Ai\Contract\Account;

interface CeilingOverrides
{
    public function place(CeilingOverrideRecord $override): void;

    // Only a window whose newest override has not expired appears, so the caller falls back to configuration for the rest.
    /**
     * @return array<string, float>
     */
    public function activeFor(Account $account): array;
}
