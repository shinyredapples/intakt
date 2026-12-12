<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Platform\Contract\PlatformServices;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Lock\Store\FlockStore;

// One lock file per delivered queue row, under var/data beside the database, so every consumer on the volume sees the same locks and a lock ends with the process that held it.
final readonly class AsyncDeliveryLocks
{
    // Taken shared by every fetch, so a recovery that takes it exclusively never sees a row Doctrine has handed out before its delivery lock exists.
    public const string CLAIM = 'async-delivery-claim';

    public function __construct(
        #[Autowire(param: PlatformServices::ASYNC_DELIVERY_LOCKS)]
        private string $directory,
        private ClockInterface $clock,
    ) {
    }

    public function claimForFetch(): SharedLockInterface
    {
        $this->makeDirectory();
        $claim = new LockFactory(new FlockStore($this->directory))->createLock(self::CLAIM);
        $claim->acquireRead(true);

        return $claim;
    }

    public function hold(string $deliveryId): HeldDelivery
    {
        $marker = $this->markerOf($deliveryId);
        $held = new HeldDelivery($marker, $this->exclusivelyLocked($marker, $deliveryId));

        try {
            $held->touch($this->clock->now());
        } catch (DeliveryLockFailed $failure) {
            $held->release();

            throw $failure;
        }

        return $held;
    }

    // A live holder reads as null and never as a time, because recovery may give back only a delivery nobody holds, and a missing marker must read as long free rather than as an error.
    public function lockedAt(string $deliveryId): ?DateTimeImmutable
    {
        $marker = $this->markerOf($deliveryId);
        $handle = @fopen($marker, 're');

        if (false === $handle) {
            return $this->neverHeld($marker);
        }

        try {
            return $this->freeSince($handle, $marker);
        } finally {
            fclose($handle);
        }
    }

    // Before any lock file is opened or read, so an unreachable directory fails instead of reading as a directory nobody holds anything in.
    private function makeDirectory(): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0o700, true) && !is_dir($this->directory)) {
            throw DeliveryLockFailed::unreachable($this->directory);
        }

        if (!is_writable($this->directory) || !is_executable($this->directory)) {
            throw DeliveryLockFailed::unreachable($this->directory);
        }
    }

    private function markerOf(string $deliveryId): string
    {
        if (1 !== preg_match('/^\d+$/', $deliveryId)) {
            throw DeliveryLockFailed::unnamed($deliveryId);
        }

        $this->makeDirectory();

        return $this->directory.'/'.$deliveryId.'.lock';
    }

    // Opened close-on-exec (mode e), because a job the consumer starts must not inherit the lock and keep a killed consumer's delivery looking alive.
    /**
     * @return resource
     */
    private function exclusivelyLocked(string $marker, string $deliveryId): mixed
    {
        $handle = @fopen($marker, 'ce');

        if (false === $handle) {
            throw DeliveryLockFailed::unreachable($marker);
        }

        $wouldBlock = 0;

        if (!flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
            fclose($handle);

            throw 1 === $wouldBlock ? DeliveryLockFailed::heldElsewhere($deliveryId) : DeliveryLockFailed::unreachable($marker);
        }

        if ($this->stillNamed($marker, $handle)) {
            return $handle;
        }

        // Opened just before a release removed it, so the lock taken is on a file nobody else can see: open the name again.
        fclose($handle);

        return $this->exclusivelyLocked($marker, $deliveryId);
    }

    /**
     * @param resource $handle
     */
    private function stillNamed(string $marker, mixed $handle): bool
    {
        clearstatcache(true, $marker);
        $named = @stat($marker);
        $open = fstat($handle);

        return false !== $named && false !== $open && $named['ino'] === $open['ino'] && $named['dev'] === $open['dev'];
    }

    private function neverHeld(string $marker): DateTimeImmutable
    {
        clearstatcache(true, $marker);

        if (file_exists($marker)) {
            throw DeliveryLockFailed::unreachable($marker);
        }

        return DateTimeImmutable::createFromTimestamp(0);
    }

    /**
     * @param resource $handle
     */
    private function freeSince(mixed $handle, string $marker): ?DateTimeImmutable
    {
        $wouldBlock = 0;

        if (!flock($handle, LOCK_SH | LOCK_NB, $wouldBlock)) {
            return 1 === $wouldBlock ? null : throw DeliveryLockFailed::unreachable($marker);
        }

        $stat = fstat($handle);
        flock($handle, LOCK_UN);

        return false === $stat ? throw DeliveryLockFailed::unreachable($marker) : DateTimeImmutable::createFromTimestamp($stat['mtime']);
    }
}
