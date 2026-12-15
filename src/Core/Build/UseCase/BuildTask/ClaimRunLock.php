<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Closure;
use Intakt\Core\Build\Contract\RunningBuildClaims;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

// One marker per claim, not per task, because the task's lock can outlive its claim, so only the exact claim tells whether the slot's build runs.
#[AsAlias(RunningBuildClaims::class)]
final readonly class ClaimRunLock implements RunningBuildClaims
{
    public function __construct(
        private LockFactory $locks,
    ) {
    }

    // Waits for the marker, because the build already holds its task's lock, so only a probe can hold it, and a probe gives it back at once.
    /**
     * @template T
     *
     * @param Closure(): T $run
     *
     * @return T
     */
    public function whileRunning(SlotClaim $claim, Closure $run): mixed
    {
        $marker = $this->markerOf($claim);
        $marker->acquire(blocking: true);

        try {
            return $run();
        } finally {
            $marker->release();
        }
    }

    #[Override]
    public function isRunning(SlotClaim $claim): bool
    {
        $probe = $this->markerOf($claim);
        if (!$probe->acquire(blocking: false)) {
            return true;
        }

        $probe->release();

        return false;
    }

    // Length-prefixed, so no project name can make the key of another project's claim.
    private function markerOf(SlotClaim $claim): LockInterface
    {
        $key = sprintf('%d:%s:%d:%d:%s', strlen($claim->project), $claim->project, $claim->task, $claim->slot, $claim->claimedAt->format('Uu'));

        return $this->locks->createLock(
            'build-claim-running-'.hash('sha256', $key),
            ttl: null,
            autoRelease: true,
        );
    }
}
