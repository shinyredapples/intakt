<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Domain;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Override;

// For a scripted replay, which must decide from the configured ceilings alone.
final readonly class NoCeilingOverrides implements CeilingOverrides
{
    #[Override]
    public function place(CeilingOverrideRecord $override): void
    {
    }

    /**
     * @return array<string, ActiveCeiling>
     */
    #[Override]
    public function activeFor(Account $account, DateTimeImmutable $at): array
    {
        return [];
    }
}
