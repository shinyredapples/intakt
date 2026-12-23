<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Override;
use Symfony\Component\Lock\Exception\LockStorageException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\PersistingStoreInterface;

// A store that cannot be reached, so a test sees what happens when a lock can be neither taken nor found busy.
final class UnreachableStore implements PersistingStoreInterface
{
    #[Override]
    public function save(Key $key): void
    {
        throw new LockStorageException('the lock store is down');
    }

    #[Override]
    public function delete(Key $key): void
    {
    }

    #[Override]
    public function exists(Key $key): bool
    {
        return false;
    }

    #[Override]
    public function putOffExpiration(Key $key, float $ttl): void
    {
        throw new LockStorageException('the lock store is down');
    }
}
