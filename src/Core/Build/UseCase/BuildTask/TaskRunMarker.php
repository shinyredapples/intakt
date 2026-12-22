<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Lock\Exception\ExceptionInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;

// What LockedTaskRuns finds while a run works. A lock store that fails leaves the run unmarked and never stops it, because the marker only tells others that it runs.
#[Exclude]
final readonly class TaskRunMarker
{
    private function __construct(
        private ?SharedLockInterface $lock,
    ) {
    }

    // Shared, because two runs of one task may overlap and each must count; waited for, because only a probe holds it alone, and a probe gives it back at once.
    public static function placedFor(BuildRun $run, LockFactory $locks): self
    {
        $lock = $locks->createLock(BuildRun::runLockKeyOf($run->project, $run->task), ttl: null);

        try {
            return new self($lock->acquireRead(blocking: true) ? $lock : null);
        } catch (ExceptionInterface) {
            return new self(null);
        }
    }

    public function lift(): void
    {
        try {
            $this->lock?->release();
        } catch (ExceptionInterface) {
            // Left behind, because the run's own outcome matters more, and the end of its process frees the lock.
        }
    }
}
