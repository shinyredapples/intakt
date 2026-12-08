<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Domain;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;

interface CeilingOverrides
{
    public function place(CeilingOverrideRecord $override): void;

    // Only a window whose newest override has not expired at the caller's moment appears, so the caller falls back to configuration for the rest and judges its readings at that same moment.
    /**
     * @return array<string, ActiveCeiling>
     */
    public function activeFor(Account $account, DateTimeImmutable $at): array;
}
