<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// the console builds this object per run for #[MapInput], so the container has no reason to hold it
#[Exclude]
final class FillBuildSlotsInput
{
    #[Argument('The project name')]
    public string $project;

    #[Option('The remote the project\'s mirror follows: a path, a file:// or an https:// URL')]
    public string $remote = '';

    #[Option('The project\'s job image the builds run in')]
    public string $image = '';
}
