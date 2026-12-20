<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\ReleaseLandingSlot;

use Intakt\Core\Merge\Contract\LandingRelease;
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

    // Completed from the enum, so a new reason needs no second list here; an unknown one is refused with the list.
    #[Argument('Why it gives its place back, one of the landing release reasons', suggestedValues: static function (): array {
        return array_column(LandingRelease::cases(), 'value');
    })]
    public string $reason;
}
