<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Override;
use Symfony\Component\Lock\Exception\LockReleasingException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\InMemoryStore;

// Fails the first release only, because the lock's destructor releases it again later, and a store that still failed then would throw outside any test.
final class ReleaseFailingStore implements PersistingStoreInterface
{
    private readonly InMemoryStore $inner;
    private bool $failed = false;

    public function __construct()
    {
        $this->inner = new InMemoryStore();
    }

    #[Override]
    public function save(Key $key): void
    {
        $this->inner->save($key);
    }

    #[Override]
    public function delete(Key $key): void
    {
        if (!$this->failed) {
            $this->failed = true;

            throw new LockReleasingException('the lock store is down');
        }

        $this->inner->delete($key);
    }

    #[Override]
    public function exists(Key $key): bool
    {
        return $this->inner->exists($key);
    }

    #[Override]
    public function putOffExpiration(Key $key, float $ttl): void
    {
        $this->inner->putOffExpiration($key, $ttl);
    }
}
