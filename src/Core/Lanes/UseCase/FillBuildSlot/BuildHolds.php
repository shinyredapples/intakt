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

    // Read before the walk and before each lookup in it (the urgent search's listing and picks past a full review cap too), so a pause or a drain committed while an earlier project was asked stops the next lookup.
    public function stopIfHeld(): void
    {
        $hold = $this->stoppingBuilds();
        if ($hold instanceof SharedHold) {
            throw new BuildsHeld($hold);
        }
    }

    // No contender while a hold keeps the slot free, from the walk's start or from any lookup in it. Logged, because a free slot beside waiting work is otherwise indistinguishable from a lane with nothing to build.
    /**
     * @param callable(): list<string> $walk
     *
     * @return list<string>
     */
    public function contendersUnlessHeld(int $slot, callable $walk): array
    {
        try {
            $this->stopIfHeld();

            return $walk();
        } catch (BuildsHeld $held) {
            $this->logger->info('A build slot stays free while a hold stops new builds.', ['slot' => $slot, 'hold' => $held->hold->value]);

            return [];
        }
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
