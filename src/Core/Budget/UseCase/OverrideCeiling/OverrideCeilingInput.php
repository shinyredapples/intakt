<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\OverrideCeiling;

use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// the console builds this object per run for #[MapInput], so the container has no reason to hold it
#[Exclude]
final class OverrideCeilingInput
{
    #[Argument('The account, written as provider.name, such as claude_code.main')]
    public string $account;

    #[Argument('The window: five-hour or weekly')]
    public string $window;

    #[Argument('The ceiling, a percent of the window from 1 to 100, such as 95 or 92.5')]
    public string $ceiling;

    #[Argument('When the override ends by itself: a UTC time such as 2026-12-09T08:00:00Z')]
    public string $until;
}
