<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

use Symfony\Component\Lock\LockInterface;

// Holds the run locks RunningBuilds took, because a build start stays closed only while its lock is held; releasing twice is harmless, as a lock no longer held releases nothing.
final readonly class ClosedBuildStarts
{
    /**
     * @param list<LockInterface> $locks
     */
    public function __construct(
        public int $running,
        private array $locks,
    ) {
    }

    public function release(): void
    {
        foreach ($this->locks as $lock) {
            $lock->release();
        }
    }
}
