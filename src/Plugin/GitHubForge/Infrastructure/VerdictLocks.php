<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Closure;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\OpenFindingsStillBeingWritten;
use Intakt\Plugin\Forge\Contract\ReviewToken;
use Intakt\Plugin\GitHubForge\Contract\GitHubForgeServices;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

// One publication of a round's verdict at a time across the workers, so two deliveries of one round cannot both find no comment and both post one.
final readonly class VerdictLocks
{
    public function __construct(
        private LockFactory $locks,
    ) {
    }

    // Not waited for, because the busy delivery fails, is retried and then finds the comment the other one posted.
    /**
     * @param Closure(): bool $publish
     */
    public function whileHeld(ReviewToken $round, Closure $publish): bool
    {
        $lock = $this->lockOf($round);
        if (!$lock->acquire()) {
            throw new ForgeWriteFailed('Another delivery is publishing this round\'s verdict.');
        }

        try {
            return $publish();
        } finally {
            $lock->release();
        }
    }

    // For a read or a removal of what a publication recorded, because a record can still be taken back or put back until its publication ends; not waited for, because a watcher tick has a time budget and asks again.
    /**
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     *
     * @throws OpenFindingsStillBeingWritten
     */
    public function betweenPublications(ReviewToken $round, Closure $work): mixed
    {
        $lock = $this->lockOf($round);
        if (!$lock->acquire()) {
            throw new OpenFindingsStillBeingWritten();
        }

        try {
            return $work();
        } finally {
            $lock->release();
        }
    }

    private function lockOf(ReviewToken $round): LockInterface
    {
        return $this->locks->createLock(GitHubForgeServices::VERDICT_LOCK_PREFIX.$round->value);
    }
}
