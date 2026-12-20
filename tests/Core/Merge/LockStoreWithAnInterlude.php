<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge;

use Closure;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\InMemoryStore;

// An in-memory lock store that runs another worker's step once, the first time a lock is taken, so a test forces that step between what the lock taker read and what it writes after taking the lock.
final class LockStoreWithAnInterlude implements PersistingStoreInterface
{
    private readonly InMemoryStore $store;

    public function __construct(
        private ?Closure $interlude,
    ) {
        $this->store = new InMemoryStore();
    }

    public function save(Key $key): void
    {
        $interlude = $this->interlude;
        $this->interlude = null;
        if ($interlude instanceof Closure) {
            $interlude();
        }

        $this->store->save($key);
    }

    public function delete(Key $key): void
    {
        $this->store->delete($key);
    }

    public function exists(Key $key): bool
    {
        return $this->store->exists($key);
    }

    public function putOffExpiration(Key $key, float $ttl): void
    {
        $this->store->putOffExpiration($key, $ttl);
    }
}
