<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge;

use Closure;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\InMemoryStore;

// Run a competing step on the first lock acquisition to force a change between the read and the write.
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
