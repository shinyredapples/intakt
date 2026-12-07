<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Budget\Contract\Holds;
use Intakt\Core\Budget\Contract\SharedHold;
use Psr\Log\LoggerInterface;

// Only pause and drain, because they stop admission itself; a back-off refuses the model call a build makes, not the slot.
final readonly class BuildHolds
{
    // A pause wins over a drain, as in the reference loop: only the owner's resume or the expiry they chose ends a pause, so it is the reason that outlasts a drain's update.
    private const array STOPPING_BUILDS = [SharedHold::Pause, SharedHold::Drain];

    public function __construct(
        private Holds $holds,
        private LoggerInterface $logger,
    ) {
    }

    public function stoppingBuilds(): ?SharedHold
    {
        $inEffect = $this->holds->sharedInEffect();

        return array_find(self::STOPPING_BUILDS, static fn (SharedHold $hold): bool => in_array($hold, $inEffect, true));
    }

    // Logged, because a free slot beside waiting work is otherwise indistinguishable from a lane with nothing to build.
    public function keepFree(int $slot): bool
    {
        $hold = $this->stoppingBuilds();
        if (!$hold instanceof SharedHold) {
            return false;
        }

        $this->logger->info('A build slot stays free while a hold stops new builds.', ['slot' => $slot, 'hold' => $hold->value]);

        return true;
    }
}
