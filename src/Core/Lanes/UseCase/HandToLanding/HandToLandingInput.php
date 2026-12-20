<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\HandToLanding;

use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// the console builds this object per run for #[MapInput], so the container has no reason to hold it
#[Exclude]
final class HandToLandingInput
{
    #[Argument('The project, as named in the configuration')]
    public string $project;

    #[Argument('The pull request whose head is ready to land')]
    public string $change;

    #[Argument('The full commit hash of the head that is ready to land')]
    public string $head;
}
