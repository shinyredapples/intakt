<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Infrastructure;

use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

// A landing job holds its project's lock while it runs, and the lock store frees it when the job's process ends, so a free lock beside a started job proves the job died.
final readonly class LandingJobLocks
{
    private const string PREFIX = 'intakt.merge.landing.';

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
}
