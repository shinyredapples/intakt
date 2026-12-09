<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use DateTimeImmutable;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Infrastructure\DeployLock;
use Intakt\Core\Budget\Infrastructure\DeployLockUnreadable;
use Intakt\Core\Budget\Infrastructure\DeployOwnership;
use Intakt\Core\Budget\Infrastructure\OwnerHolds;
use NoDiscard;
use Throwable;

// A deploy drains under the deploy lock and keeps it while it runs, so a second deploy is refused and intakt:undrain leaves the drain alone until the deploy's process is gone.
final readonly class DeployDrain
{
    public function __construct(
        private DeployOwnership $ownership,
        private OwnerHolds $holds,
    ) {
    }

    /**
     * @throws OneDeployAtATime
     * @throws DeployLockUnreadable
     */
    #[NoDiscard]
    public function place(DateTimeImmutable $until): DeployLock
    {
        $ownership = $this->ownership->claim() ?? throw new OneDeployAtATime('Another deploy owns this install, so this one changed nothing. Wait for it to end; if its process was killed, run intakt:undrain and deploy again.');
        $this->drainHolding($ownership, $until);

        return $ownership;
    }

    private function drainHolding(DeployLock $ownership, DateTimeImmutable $until): void
    {
        try {
            $this->holds->place(SharedHold::Drain, $until);
            // Boundary: a deploy whose drain was not placed gives its ownership back and rethrows, so it refuses no later deploy.
        } catch (Throwable $failure) {
            $ownership->release();

            throw $failure;
        }
    }
}
