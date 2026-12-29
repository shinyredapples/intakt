<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Build\Contract\RunningTaskBuilds;
use Override;
use Symfony\Component\Lock\LockFactory;

// Read from the lock each run shares, never from the ledger's step rows, because a killed run writes no last row and would look running for good.
final readonly class LockedTaskRuns implements RunningTaskBuilds
{
    public function __construct(
        private LockFactory $locks,
    ) {
    }

    #[Override]
    public function isRunning(string $project, int $task): bool
    {
        $probe = $this->locks->createLock(BuildRun::runLockKeyOf($project, $task), ttl: null);

        if (!$probe->acquire(blocking: false)) {
            return true;
        }

        $probe->release();

        return false;
    }
}
