<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\UseCase\CheckMainHead;

use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// the console builds this object per run for #[MapInput], so the container has no reason to hold it
#[Exclude]
final class CheckMainHeadInput
{
    #[Argument('A bare repository whose HEAD names main, such as the project\'s mirror')]
    public string $repository;

    #[Argument('The project\'s job image the check runs in')]
    public string $image;

    #[Option('The project\'s check command, run instead of the gates that fill the cache')]
    public ?string $checkCommand = null;
}
