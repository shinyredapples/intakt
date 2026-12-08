<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Domain;

use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowUse;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Kept together because every ceiling of an account is judged against the pool's pace of the same moment.
#[Exclude]
final readonly class CurrentUses
{
    /**
     * @param array<string, WindowUse> $byWindow
     */
    public function __construct(
        public array $byWindow,
        public WeekPace $pace,
    ) {
    }

    public function of(UsageWindow $window): ?WindowUse
    {
        return $this->byWindow[$window->value] ?? null;
    }
}
