<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// the console builds this object per run for #[MapInput], so the container has no reason to hold it
#[Exclude]
final class ReworkPullRequestInput
{
    #[Argument('The project name')]
    public string $project;

    #[Argument('The pull request number')]
    public int $number;

    #[Option('The remote to mirror: a path, a file:// or an https:// URL')]
    public ?string $remote = null;

    #[Option('The folder to clone the pull request\'s branch into, which must not exist yet')]
    public ?string $directory = null;

    #[Option('The project\'s job image the build job runs in')]
    public ?string $image = null;
}
