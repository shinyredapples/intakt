<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use Closure;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

// One deploy owns the install at a time through an operating-system lock on a file every process of the install shares, so a killed owner gives it up without anyone cleaning up.
final readonly class DeployOwnership
{
    private const string FILE = 'intakt-deploy.lock';

    public function __construct(
        private string $directory,
    ) {
    }

    /**
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     *
     * @throws DeployInProgress     when another process owns the deploy
     * @throws DeployLockUnreadable when the lock cannot be opened or taken
     */
    public function whileOwned(Closure $work): mixed
    {
        $lock = $this->open();

        // Closing gives the lock back, also when the work throws.
        try {
            $this->take($lock);

            return $work();
        } finally {
            fclose($lock);
        }
    }

    private function lockFile(): string
    {
        return $this->directory.'/'.self::FILE;
    }

    /**
     * @return resource
     */
    private function open(): mixed
    {
        try {
            new Filesystem()->mkdir($this->directory);
        } catch (IOException $failure) {
            throw DeployLockUnreadable::at($this->lockFile(), $failure->getMessage());
        }

        // Close-on-exec ("e"), because a command the owner starts must not inherit the lock and keep it after the owner was killed; never removed, because a new file would let two processes lock different files.
        $lock = @fopen($this->lockFile(), 'ce');

        if (false === $lock) {
            throw DeployLockUnreadable::at($this->lockFile(), error_get_last()['message'] ?? 'unknown reason');
        }

        return $lock;
    }

    /**
     * @param resource $lock
     */
    private function take(mixed $lock): void
    {
        if (flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
            return;
        }

        if (1 === $wouldBlock) {
            throw DeployInProgress::at($this->lockFile());
        }

        throw DeployLockUnreadable::at($this->lockFile(), error_get_last()['message'] ?? 'unknown reason');
    }
}
