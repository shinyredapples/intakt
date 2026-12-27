<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Infrastructure;

use Override;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Exception\LockStorageException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\PersistingStoreInterface;

// Not Symfony's FlockStore, because every command its process starts inherits the open lock file, so a git command that outlives a killed run would keep that run's lock.
final readonly class CloseOnExecFlockStore implements PersistingStoreInterface
{
    public function __construct(
        // In the share directory, because every process of one install shares it and clearing the cache must not drop a running build's lock file.
        #[Autowire('%kernel.share_dir%/rework-runs')]
        private string $directory,
    ) {
    }

    #[Override]
    public function save(Key $key): void
    {
        if ($this->exists($key)) {
            return;
        }

        $file = $this->open($key);

        if (!flock($file, LOCK_EX | LOCK_NB, $wouldBlock)) {
            fclose($file);

            throw 1 === $wouldBlock ? new LockConflictedException() : new LockStorageException(sprintf('The lock files in %s cannot be locked.', $this->directory));
        }

        $key->setState(self::class, $file);
        $key->markUnserializable();
    }

    // The file stays, because removing it would let two processes lock different files of one name.
    #[Override]
    public function delete(Key $key): void
    {
        if (!$this->exists($key)) {
            return;
        }

        $file = $key->getState(self::class);
        $key->removeState(self::class);

        if (is_resource($file)) {
            fclose($file);
        }
    }

    #[Override]
    public function exists(Key $key): bool
    {
        return $key->hasState(self::class);
    }

    // Nothing to extend, because the lock lasts as long as its process keeps the file open.
    #[Override]
    public function putOffExpiration(Key $key, float $ttl): void
    {
    }

    /**
     * @return resource
     */
    private function open(Key $key): mixed
    {
        new Filesystem()->mkdir($this->directory);
        // The "e" is close-on-exec; hashed, because a key can hold characters a file name cannot.
        $file = @fopen($this->directory.'/'.hash('sha256', (string) $key).'.lock', 'ce');

        return false === $file ? throw new LockStorageException(sprintf('No lock file can be opened in %s.', $this->directory)) : $file;
    }
}
