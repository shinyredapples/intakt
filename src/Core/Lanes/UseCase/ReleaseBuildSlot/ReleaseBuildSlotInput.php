<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\ReleaseBuildSlot;

use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// the console builds this object per run for #[MapInput], so the container has no reason to hold it
#[Exclude]
final class ReleaseBuildSlotInput
{
    #[Argument('The project, as named in the configuration')]
    public string $project;

    #[Argument('The issue number of the task whose build cannot start')]
    public int $task;

    #[Argument('Why the task cannot start, kept on the task while it waits')]
    public string $reason;
}
