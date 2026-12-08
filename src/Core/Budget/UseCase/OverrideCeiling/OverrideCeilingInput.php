<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\OverrideCeiling;

use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// the console builds this object per run for #[MapInput], so the container has no reason to hold it
#[Exclude]
final class OverrideCeilingInput
{
    #[Argument('The account, as provider.name such as claude_code.main')]
    public string $account;

    #[Argument('The usage window: five-hour or weekly')]
    public string $window;

    #[Argument('The ceiling in percent, from 1 to 100')]
    public string $ceiling;

    #[Argument('When the override ends, a UTC moment in the future such as 2026-12-10T08:00:00Z')]
    public string $until;
}
