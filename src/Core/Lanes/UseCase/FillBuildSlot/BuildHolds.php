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

    // No contender while a hold keeps the slot free, and null while none does, so the fill goes on to the review cap. Logged, because a free slot beside waiting work is otherwise indistinguishable from a lane with nothing to build.
    /**
     * @return list<string>|null
     */
    public function contendersWhileHeld(int $slot): ?array
    {
        $hold = $this->stoppingBuilds();
        if (!$hold instanceof SharedHold) {
            return null;
        }

        $this->logger->info('A build slot stays free while a hold stops new builds.', ['slot' => $slot, 'hold' => $hold->value]);

        return [];
    }

    // Read again inside the claim, so a hold committed after the walk's check rolls the claim back.
    public function refusal(): ?Claim
    {
        return $this->stoppingBuilds() instanceof SharedHold ? Claim::OnHold : null;
    }

    private function stoppingBuilds(): ?SharedHold
    {
        $inEffect = $this->holds->sharedInEffect();

        return array_find(self::STOPPING_BUILDS, static fn (SharedHold $hold): bool => in_array($hold, $inEffect, true));
    }
}
