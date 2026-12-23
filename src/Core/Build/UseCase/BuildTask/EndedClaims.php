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

    // Under the lock every delivery builds under, so none can start between this check and the mark. Not while another delivery holds it, because that delivery's own end or failure releases the slot.
    #[Override]
    public function endUnlessBuilding(SlotClaim $claim, Closure $release): void
    {
        $build = $this->buildOf($claim);
        $lock = $this->locks->createLock(
            BuildClaimedTaskHandler::runLockKeyOf($build),
            ttl: null,
            autoRelease: true,
        );

        if (!$lock->acquire(blocking: false)) {
            return;
        }

        try {
            // Asked under the lock, because the delivery that held it until now may have ended the claim.
            if (!$this->finished->finished($build)) {
                $this->finished->markFinishedWith($build, $release);
            }
        } finally {
            $lock->release();
        }
    }

    private function buildOf(SlotClaim $claim): BuildClaimedTask
    {
        return new BuildClaimedTask($claim->project, $claim->task, $claim->slot, $claim->claimedAt);
    }
}
