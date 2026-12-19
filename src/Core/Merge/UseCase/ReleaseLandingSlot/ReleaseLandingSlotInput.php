<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\ReleaseLandingSlot;

use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// the console builds this object per run for #[MapInput], so the container has no reason to hold it
#[Exclude]
final class ReleaseLandingSlotInput
{
    #[Argument('The project, as named in the configuration')]
    public string $project;

    #[Argument('The pull request whose head waits or lands')]
    public string $change;

    #[Argument('Why it gives its place back: merged, merged_head_ci_failed, no_longer_ready, wait_ceiling or job_died')]
    public string $reason;
}
