<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\Infrastructure;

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

    // Bounded, because each retry follows a release by another consumer, and a name that keeps changing under every open is a fault, not a race to wait out.
    private const int OPENS = 8;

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
        for ($open = 1; $open <= self::OPENS; ++$open) {
            $handle = $this->lockedFile($marker, $deliveryId);

            if ($this->stillNamed($marker, $handle)) {
                return $handle;
            }

            // Opened just before a release removed or replaced it, so the lock taken is on a file nobody else can see: open the name again.
            fclose($handle);
        }

        throw DeliveryLockFailed::unreachable($marker);
    }

    /**
     * @return resource
     */
    private function lockedFile(string $marker, string $deliveryId): mixed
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

        return $handle;
    }

    // An unreadable open file or an unreachable directory throws instead of passing for a race; a name that cannot be read in a reachable directory counts as removed, and the bounded opens end a persistent failure.
    /**
     * @param resource $handle
     */
    private function stillNamed(string $marker, mixed $handle): bool
    {
        $open = @fstat($handle);

        if (false === $open) {
            fclose($handle);

            throw DeliveryLockFailed::unreachable($marker);
        }

        clearstatcache(true, $marker);
        $named = @stat($marker);

        if (false !== $named) {
            return $named['ino'] === $open['ino'] && $named['dev'] === $open['dev'];
        }

        try {
            $this->makeDirectory();
        } catch (DeliveryLockFailed $failure) {
            fclose($handle);

            throw $failure;
        }

        return false;
    }
}
