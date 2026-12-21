<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Override;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\PersistingStoreInterface;

// A store whose locks the test lets run out, because the in-memory store keeps a lock forever; a free key is taken again on renewal and a key another holder took refuses it, as a database store treats an expired row.
final class ExpiringStore implements PersistingStoreInterface
{
    /** @var array<string, string> */
    private array $holders = [];

    public function expire(): void
    {
        $this->holders = [];
    }

    #[Override]
    public function save(Key $key): void
    {
        $this->take($key);
    }

    #[Override]
    public function delete(Key $key): void
    {
        if ($this->exists($key)) {
            unset($this->holders[(string) $key]);
        }
    }

    #[Override]
    public function exists(Key $key): bool
    {
        return ($this->holders[(string) $key] ?? null) === $this->tokenOf($key);
    }

    #[Override]
    public function putOffExpiration(Key $key, float $ttl): void
    {
        $this->take($key);
    }

    private function take(Key $key): void
    {
        $holder = $this->holders[(string) $key] ?? null;

        if (null !== $holder && $holder !== $this->tokenOf($key)) {
            throw new LockConflictedException();
        }

        $this->holders[(string) $key] = $this->tokenOf($key);
    }

    private function tokenOf(Key $key): string
    {
        if (!$key->hasState(self::class)) {
            $key->setState(self::class, bin2hex(random_bytes(16)));
        }

        $token = $key->getState(self::class);

        return is_string($token) ? $token : throw new LockConflictedException();
    }
}
