<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\OverrideCeiling;

use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The console builds this object per run for #[MapInput], so the container has no reason to hold it.
#[Exclude]
final class OverrideCeilingInput
{
    #[Argument('The account as provider or provider.name, such as claude_code or claude_code.team')]
    public string $account;

    #[Argument('The window: five-hour or weekly')]
    public string $window;

    #[Argument('The ceiling in percent, above 0 and at most 100')]
    public float $percent;

    #[Argument('A UTC moment such as 2026-12-24T18:00 at which the configured ceiling returns')]
    public string $until;
}
