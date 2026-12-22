<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\ReleaseBuildSlot;

use Intakt\Core\Lanes\Contract\BuildEnd;
use Intakt\Core\Lanes\Contract\EndedBuilds;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Messenger\MessageBusInterface;

// The same message intakt:lanes:release queues, so a slot has one way to be freed.
#[AsAlias(EndedBuilds::class)]
final readonly class QueuedSlotRelease implements EndedBuilds
{
    public function __construct(
        private MessageBusInterface $commands,
    ) {
    }

    #[Override]
    public function release(SlotClaim $claim, BuildEnd $end): void
    {
        $this->commands->dispatch(new ReleaseBuildSlot($claim->project, $claim->slot, $claim->task, $this->reasonOf($end), $end, $claim->claimedAt));
    }

    // Fixed words, because a parked task keeps them for the Maintainer and a failure's own text can hold what a build wrote.
    private function reasonOf(BuildEnd $end): string
    {
        return match ($end) {
            BuildEnd::Pushed => 'the build pushed its change',
            BuildEnd::Failed => 'the build failed',
            BuildEnd::Asked => 'the build asked a question',
            BuildEnd::NotStarted => 'the build could not start',
        };
    }
}
