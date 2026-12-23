<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Closure;
use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Core\Build\Contract\ClaimedBuilds;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Lock\LockFactory;

#[AsAlias(ClaimedBuilds::class)]
final readonly class EndedClaims implements ClaimedBuilds
{
    public function __construct(
        private FinishedClaims $finished,
        private LockFactory $locks,
    ) {
    }

    #[Override]
    public function hasEnded(SlotClaim $claim): bool
    {
        return $this->finished->finished($this->buildOf($claim));
    }

    // Not waited for, because a delivery that holds the lock releases the slot itself, and the next check for stranded claims looks again at a slot left held.
    #[Override]
    public function unlessBuilding(SlotClaim $claim, Closure $step): void
    {
        $lock = $this->locks->createLock(
            BuildClaimedTaskHandler::runLockKeyOf($this->buildOf($claim)),
            ttl: null,
            autoRelease: true,
        );

        if (!$lock->acquire(blocking: false)) {
            return;
        }

        try {
            $step();
        } finally {
            $lock->release();
        }
    }

    // Asked again here, because the delivery that held the lock until now may have ended the claim.
    #[Override]
    public function endWith(SlotClaim $claim, Closure $release): void
    {
        $build = $this->buildOf($claim);

        if (!$this->finished->finished($build)) {
            $this->finished->markFinishedWith($build, $release);
        }
    }

    private function buildOf(SlotClaim $claim): BuildClaimedTask
    {
        return new BuildClaimedTask($claim->project, $claim->task, $claim->slot, $claim->claimedAt);
    }
}
