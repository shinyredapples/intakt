<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Domain;

use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowUse;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The readings of one account that still say something, with the pace of the pool they are judged against.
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
