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
    // Half a second in all, because a probe gives the lock back at once and a build must never wait on one that hangs.
    private const int TRIES = 10;
    private const int PAUSE_MICROSECONDS = 50_000;

    private function __construct(
        private ?SharedLockInterface $lock,
    ) {
    }

    // Shared, because two runs of one task may overlap and each must count; tried a few times, because only a probe holds it alone, and a run that still cannot take it goes on unmarked.
    public static function placedFor(BuildRun $run, LockFactory $locks): self
    {
        $lock = $locks->createLock(BuildRun::runLockKeyOf($run->project, $run->task), ttl: null);

        try {
            for ($try = 1; $try <= self::TRIES; ++$try) {
                if ($lock->acquireRead(blocking: false)) {
                    return new self($lock);
                }

                usleep(self::PAUSE_MICROSECONDS);
            }
        } catch (ExceptionInterface) {
            // Goes on unmarked, because the marker only tells others that the run works.
        }

        return new self(null);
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
