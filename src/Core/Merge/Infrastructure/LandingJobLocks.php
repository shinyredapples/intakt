<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Infrastructure;

use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

// A worker's death frees the lock, so the scheduler can detect a started job that died.
final readonly class LandingJobLocks
{
    private const string PREFIX = 'merge-landing-job-';
    private const string PUSH_PREFIX = 'merge-landing-push-';
    private const string FINISH_PREFIX = 'merge-landing-finish-';

    public function __construct(
        private LockFactory $locks,
    ) {
    }

    // Hashed, because a project name may hold characters a lock file name may not.
    public function lockOf(string $project): LockInterface
    {
        return $this->locks->createLock(self::PREFIX.hash('sha256', $project), autoRelease: false);
    }

    // Thrown as a retry, because another worker still runs this project's landing job and the slot changes hands only when it ends.
    public function acquireFor(string $project): LockInterface
    {
        $lock = $this->lockOf($project);
        if (!$lock->acquire()) {
            throw LandingJobBusy::of($project);
        }

        return $lock;
    }

    // Apart from the job's lock, because a turn may end while its job reads the forge but not while it pushes.
    public function pushLockOf(string $project): LockInterface
    {
        return $this->locks->createLock(self::PUSH_PREFIX.hash('sha256', $project), autoRelease: false);
    }

    // Apart from both, because the next head lands while the last landing's task and branch are still being finished.
    public function finishLockOf(string $project): LockInterface
    {
        return $this->locks->createLock(self::FINISH_PREFIX.hash('sha256', $project), autoRelease: false);
    }

    // Asked inside LandingSlots::inTurnOf and not kept, because a job that takes the lock later checks its turn under that same row lock before it pushes.
    public function isPushing(string $project): bool
    {
        $lock = $this->pushLockOf($project);
        if (!$lock->acquire()) {
            return true;
        }

        $lock->release();

        return false;
    }
}
