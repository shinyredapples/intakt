<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use Closure;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

// One deploy owns the install at a time through an operating-system lock on a file every process of the install shares, so a killed owner gives it up without anyone cleaning up.
final readonly class DeployOwnership
{
    private const string FILE = 'intakt-deploy.lock';

    // Two seconds, because an undrain holds the lock only through one delete, while a second deploy should still be refused while its owner watches.
    private const string WAIT = '+2 seconds';

    private const float RETRY_SECONDS = 0.05;

    public function __construct(
        private string $directory,
        // Monotonic, because a wall clock set back during the wait would lengthen it.
        #[Autowire(service: MonotonicClock::class)]
        private ClockInterface $clock,
    ) {
    }

    /**
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     *
     * @throws DeployInProgress
     * @throws DeployLockUnreadable
     */
    public function whileOwned(Closure $work): mixed
    {
        $lock = $this->open();

        // Closed in finally, because closing is what gives the lock back, also when the work throws.
        try {
            if (!$this->tryToTake($lock)) {
                throw DeployInProgress::at($this->lockFile());
            }

            return $work();
        } finally {
            fclose($lock);
        }
    }

    // A deploy's claim waits a little, because an undrain holds the lock only while it deletes, and the deploy places its drain inside the work, after that delete.
    /**
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     *
     * @throws DeployInProgress
     * @throws DeployLockUnreadable
     */
    public function claim(Closure $work): mixed
    {
        $lock = $this->open();

        try {
            $this->waitFor($lock);

            return $work();
        } finally {
            fclose($lock);
        }
    }

    // Probed with a shared lock given back at once, so a reader learns whether a deploy or an undrain owns the install without keeping either one out for longer than the probe.
    /**
     * @throws DeployLockUnreadable
     */
    public function isTaken(): bool
    {
        $lock = $this->open();

        try {
            if (flock($lock, LOCK_SH | LOCK_NB, $wouldBlock)) {
                return false;
            }

            if (1 === $wouldBlock) {
                return true;
            }

            throw DeployLockUnreadable::at($this->lockFile(), error_get_last()['message'] ?? 'unknown reason');
        } finally {
            fclose($lock);
        }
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

        // Checked before opening, because opening a FIFO without a reader blocks before the non-blocking lock is ever tried.
        if (file_exists($this->lockFile()) && !is_file($this->lockFile())) {
            throw DeployLockUnreadable::at($this->lockFile(), 'it is not a regular file');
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
    private function tryToTake(mixed $lock): bool
    {
        if (flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
            return true;
        }

        if (1 === $wouldBlock) {
            return false;
        }

        throw DeployLockUnreadable::at($this->lockFile(), error_get_last()['message'] ?? 'unknown reason');
    }

    private function lockFile(): string
    {
        return $this->directory.'/'.self::FILE;
    }

    /**
     * @param resource $lock
     */
    private function waitFor(mixed $lock): void
    {
        $deadline = $this->clock->now()->modify(self::WAIT);

        // Tried once more at the deadline itself, so a lock given back right at the end of the wait is still taken, also when the sleep overshot the deadline.
        while (!$this->tryToTake($lock)) {
            if ($this->clock->now() >= $deadline) {
                throw DeployInProgress::forAnotherDeploy($this->lockFile());
            }

            // Capped at the time left, so a retry step never adds a full interval past the deadline.
            $left = (float) $deadline->format('U.u') - (float) $this->clock->now()->format('U.u');
            $this->clock->sleep(max(0.0, min(self::RETRY_SECONDS, $left)));
        }
    }
}
