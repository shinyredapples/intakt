<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The console builds this object per run for #[MapInput], so the container has no reason to hold it; the program's argument is not named command, which Symfony's own command argument already is.
#[Exclude]
final class DrainInput
{
    #[Option('Wait until no build or review runs')]
    public bool $wait = false;

    /** @var list<string> */
    #[Argument('The command to run once idle, after --')]
    public array $program = [];
}
