<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\Land;

use Closure;
use Intakt\Core\Merge\Infrastructure\LandingJobLocks;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;

// Every release asks for this lock under the slot's row lock, so a turn found there after the lock was taken cannot end before the push did.
final readonly class TurnPush
{
    public function __construct(
        private LandingSlots $slots,
        private LandingJobLocks $locks,
    ) {
    }

    /**
     * @template T
     *
     * @param Closure(): T $push
     *
     * @return T
     *
     * @throws ForgeRateLimited
     * @throws ForgeWriteFailed
     * @throws LandingTurnEnded
     */
    public function during(Land $land, Closure $push): mixed
    {
        $lock = $this->locks->pushLockOf($land->project);
        // Waited for, because a release holds it only for the moment it asks.
        $lock->acquire(true);

        try {
            if ($this->slots->inTurnOf($land->project, fn (): ?int => $this->slots->holderOf($land->project)?->turn) !== $land->turn) {
                throw LandingTurnEnded::of($land->project);
            }

            return $push();
        } finally {
            $lock->release();
        }
    }
}
