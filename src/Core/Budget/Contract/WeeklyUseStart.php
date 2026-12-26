<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Carries the reading itself, because the store drops it once later readings of the week arrive, so it cannot be read back at the end.
#[Exclude]
final readonly class WeeklyUseStart
{
    public function __construct(
        public Account $account,
        public DateTimeImmutable $at,
        public WindowUse $use,
    ) {
    }
}
