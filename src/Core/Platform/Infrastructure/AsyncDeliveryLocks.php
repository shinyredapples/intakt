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

    // Dated and named apart from the earlier undated <id>.lock files and from the claim's own .lock file, so neither is ever read as a dated marker.
    public const string MARKER = '.delivered';

    // Bounded, because each retry follows a release by another consumer, and a name that keeps changing under every open is a fault, not a race to wait out.
    private const int OPENS = 8;

    // The longest a transport call may take for the date read after it to be written, so a marker's date is never more than this after its row's delivered_at.
    private const int TOUCH_WINDOW = 10;

    public function __construct(
        #[Autowire(param: PlatformServices::ASYNC_DELIVERY_LOCKS)]
        private string $directory,
        private ClockInterface $clock,
        #[Autowire(param: PlatformServices::ASYNC_REDELIVER_TIMEOUT)]
        private int $redeliverTimeout,
    ) {
    }

    public function claimForFetch(): SharedLockInterface
    {
        $this->makeDirectory();
        $claim = new LockFactory(new FlockStore($this->directory))->createLock(self::CLAIM);
        $claim->acquireRead(true);

        return $claim;
    }

    // The date replaces whatever an earlier holder left, and a hold too late to date it leaves the marker empty, so an old date never stands for this delivery.
    public function hold(string $deliveryId, DateTimeImmutable $transportAskedAt): HeldDelivery
    {
        $marker = $this->markerOf($deliveryId);
        $held = new HeldDelivery($marker, $this->exclusivelyLocked($marker, $deliveryId));

        try {
            if (!$this->datedWithinTheWindow($held, $transportAskedAt)) {
                $held->clearDate();
            }
        } catch (DeliveryLockFailed $failure) {
            $held->release();

            throw $failure;
        }

        return $held;
    }

    // Refused from the cutoff on, because the update could then land after the row's redeliver timeout: the date is at most one window after the row's delivered_at, and the update takes at most one more.
    public function mayKeepAlive(HeldDelivery $held, DateTimeImmutable $at): bool
    {
        $date = $held->writtenDate();

        return $date instanceof DateTimeImmutable
            && $at < $date->modify(sprintf('+%d seconds', $this->redeliverTimeout - 2 * self::TOUCH_WINDOW));
    }

    // The date is read after the transport answered, so it is never older than the delivered_at the transport wrote; a clock that went back, or a call that took the whole window, writes nothing.
    public function datedWithinTheWindow(HeldDelivery $held, DateTimeImmutable $transportAskedAt): bool
    {
        $answeredAt = $this->clock->now();

        if ($answeredAt < $transportAskedAt || $answeredAt >= $transportAskedAt->modify(sprintf('+%d seconds', self::TOUCH_WINDOW))) {
            return false;
        }

        $held->writeDate($answeredAt);

        return true;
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
        // \z, not $, because $ also matches before a trailing newline.
        if (1 !== preg_match('/\A\d+\z/', $deliveryId)) {
            throw DeliveryLockFailed::unnamed($deliveryId);
        }

        $this->makeDirectory();

        return $this->directory.'/'.$deliveryId.self::MARKER;
    }

    // Opened close-on-exec (mode e), because a job the consumer starts must not inherit the lock and keep a killed consumer's delivery looking alive; read and write (mode +), because the holder reads its own date back before a keepalive.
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
        $handle = @fopen($marker, 'c+e');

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
