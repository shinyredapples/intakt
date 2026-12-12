<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Build\Contract\ClosedBuildStarts;
use Intakt\Core\Build\Contract\RunningBuilds;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Lock\LockFactory;

// The lock BuildClaimedTaskHandler holds for a whole run, so a held lock is a build that runs, and a claim whose message waits in the queue, or that queued none (a rework), is not.
#[AsAlias(RunningBuilds::class)]
final readonly class RunLockedBuildStarts implements RunningBuilds
{
    public function __construct(
        private LockFactory $locks,
    ) {
    }

    #[Override]
    public function closeIdle(array $claims): ClosedBuildStarts
    {
        $taken = [];
        $running = 0;

        // One lock per task, because a second lock of the same key in this process would find the first one held and count it as running.
        foreach (array_unique(array_map(BuildClaimedTaskHandler::runLockKeyOf(...), $claims)) as $key) {
            $lock = $this->locks->createLock(
                $key,
                ttl: null,
                autoRelease: true,
            );

            if ($lock->acquire(blocking: false)) {
                $taken[] = $lock;
            } else {
                ++$running;
            }
        }

        return new ClosedBuildStarts($running, $taken);
    }
}
