<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Platform\Contract\PlatformServices;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Lock\Store\FlockStore;

// One lock file and one dated marker per delivered queue row, under var/data beside the database, so every consumer on the volume sees the same locks and a lock ends with the process that held it.
final readonly class AsyncDeliveryLocks
{
    // Taken shared by every fetch, so a recovery that takes it exclusively never sees a row Doctrine has handed out before its delivery lock exists.
    public const string CLAIM = 'async-delivery-claim';

    // The name every release since #4956 locks, so a worker of an earlier release and one of this release never hold the same row at once; the claim's FlockStore file is named sf.<key>.<hash>.lock, never digits alone.
    public const string LOCK = '.lock';

    // Kept apart from the lock file, because an earlier release neither writes nor removes it, so an earlier worker's lock never passes for a dated one.
    public const string MARKER = '.delivered';

    // Bounded, because each retry follows a release by another consumer, and a name that keeps changing under every open is a fault, not a race to wait out.
    private const int OPENS = 8;

    // The longest a transport call may take for the date read after it to be written, so a marker's date is never more than this after its row's delivered_at.
    private const int TOUCH_WINDOW = 10;

    // Tried without waiting and bounded, because a fetch holds the claim for a moment only, and a recovery must fail instead of hanging behind a consumer that never lets go.
    private const int CLAIM_TRIES = 50;
    private const float CLAIM_PAUSE = 0.1;

    public function __construct(
        #[Autowire(param: PlatformServices::ASYNC_DELIVERY_LOCKS)]
        private string $directory,
        private ClockInterface $clock,
        #[Autowire(param: PlatformServices::ASYNC_REDELIVER_TIMEOUT)]
        private int $redeliverTimeout,
        // Monotonic, because a wall clock set back during a transport call would shorten it and let a late call date its marker.
        #[Autowire(service: MonotonicClock::class)]
        private ClockInterface $monotonicClock,
    ) {
    }

    // The monotonic clock first, so everything after it, the wall-clock read included, counts against the touch window even when the wall clock steps.
    public function transportAskedAt(): TransportCallStart
    {
        $monotonic = $this->monotonicClock->now();

        return new TransportCallStart($monotonic, $this->clock->now());
    }

    public function claimForFetch(): SharedLockInterface
    {
        $this->makeDirectory();
        $claim = new LockFactory(new FlockStore($this->directory))->createLock(self::CLAIM);
        $claim->acquireRead(true);

        return $claim;
    }

    // Exclusive, so no fetch runs between Doctrine marking a row delivered and the receiver taking that row's lock while the recovery judges the rows.
    public function claimForRecovery(): LockInterface
    {
        $this->makeDirectory();
        $claim = new LockFactory(new FlockStore($this->directory))->createLock(self::CLAIM);

        for ($try = 1; $try <= self::CLAIM_TRIES; ++$try) {
            if ($claim->acquire(false)) {
                return $claim;
            }

            $this->clock->sleep(self::CLAIM_PAUSE);
        }

        throw DeliveryLockFailed::claimBusy($this->directory);
    }

    // The directory is made and checked before it is listed, so an unreachable one fails instead of reading as a directory without locks.
    /**
     * @return list<string>
     */
    public function deliveryIdsWithLockFiles(): array
    {
        $this->makeDirectory();
        $names = @scandir($this->directory);

        if (false === $names) {
            throw DeliveryLockFailed::unreachable($this->directory);
        }

        $pattern = '/\A(\d+)'.preg_quote(self::LOCK, '/').'\z/';
        $ids = [];

        foreach ($names as $name) {
            if (1 === preg_match($pattern, $name, $match)) {
                $ids[] = $match[1];
            }
        }

        return $ids;
    }

    // Only a lock file that exists and nobody holds is taken, so a recovery never creates a lock for a row no consumer locked and never takes a live consumer's; read-only, because flock() needs no write access.
    public function freeHold(string $deliveryId): ?HeldDelivery
    {
        $lockFile = $this->fileOf($deliveryId, self::LOCK);
        $lock = @fopen($lockFile, 're');

        if (false === $lock) {
            clearstatcache(true, $lockFile);

            return file_exists($lockFile) ? throw DeliveryLockFailed::unreachable($lockFile) : null;
        }

        $wouldBlock = 0;

        if (!flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
            fclose($lock);

            return 1 === $wouldBlock ? null : throw DeliveryLockFailed::unreachable($lockFile);
        }

        if (!$this->stillNamed($lockFile, $lock)) {
            // Released and removed by its holder while it was opened here, so its row was settled or is someone else's now.
            fclose($lock);

            return null;
        }

        $marker = $this->fileOf($deliveryId, self::MARKER);

        return new HeldDelivery($lockFile, $lock, $marker, $this->openedOrGivenBack($marker, $lockFile, $lock));
    }

    // A free lock proves its row's current delivery abandoned only when its marker was dated within the touch window from that delivery's delivered_at, because the holder writes it no earlier than the transport's update and less than a window after; a stale marker of an earlier delivery, or no date, proves nothing.
    public function provesAbandoned(HeldDelivery $held, DateTimeImmutable $deliveredAt): bool
    {
        $date = $held->writtenDate();

        return $date instanceof DateTimeImmutable && $date >= $deliveredAt && $date <= $this->windowEnd($deliveredAt);
    }

    // The date replaces whatever an earlier holder left, and a hold too late to date it leaves the marker empty, so an old date never stands for this delivery.
    public function hold(string $deliveryId, TransportCallStart $transportAskedAt): HeldDelivery
    {
        $lockFile = $this->fileOf($deliveryId, self::LOCK);
        $lock = $this->exclusivelyLocked($lockFile, $deliveryId);
        $marker = $this->fileOf($deliveryId, self::MARKER);
        $held = new HeldDelivery($lockFile, $lock, $marker, $this->openedOrGivenBack($marker, $lockFile, $lock));

        try {
            $this->dateWithinTheWindow($held, $transportAskedAt);
        } catch (DeliveryLockFailed $failure) {
            $held->release();

            throw $failure;
        }

        return $held;
    }

    // Refused from the cutoff on, because the update could then land after the row's redeliver timeout: two wall-clock steps under the window can cancel between the two wall readings of a call, so the date can be nearly two windows after the row's delivered_at, and the keepalive's own update, with the same canceling steps, nearly two windows after its check. Checked on the wall reading the touch window starts with, so no pause between the check and the transport's answer escapes the window.
    public function mayKeepAlive(HeldDelivery $held, TransportCallStart $transportAskedAt): bool
    {
        $date = $held->writtenDate();

        return $date instanceof DateTimeImmutable
            && $transportAskedAt->wall < $date->modify(sprintf('+%d seconds', $this->redeliverTimeout - 4 * self::TOUCH_WINDOW));
    }

    // The date is read after the transport answered, so it is never older than the delivered_at the transport wrote, and before the last monotonic reading, so a process suspended after reading it is caught by the window instead of writing a stale date. A call that took the whole window on either clock empties the marker instead, because the transport may have moved delivered_at into the same second as the date left from before, and that date must not pass for this delivery's. The wall clock is bounded too, because a forward step during the call would put the date further after delivered_at than the monotonic time shows; a backward step only makes the date earlier, which never passes for proof and moves the cutoff earlier.
    public function dateWithinTheWindow(HeldDelivery $held, TransportCallStart $transportAskedAt): bool
    {
        $date = $this->clock->now();
        $answeredAt = $this->monotonicClock->now();

        if (!$this->withinTheWindow($transportAskedAt->monotonic, $answeredAt) || $date >= $this->windowEnd($transportAskedAt->wall)) {
            $held->clearDate();

            return false;
        }

        $held->writeDate($date);

        return true;
    }

    private function withinTheWindow(DateTimeImmutable $askedAt, DateTimeImmutable $answeredAt): bool
    {
        return $answeredAt >= $askedAt && $answeredAt < $this->windowEnd($askedAt);
    }

    private function windowEnd(DateTimeImmutable $start): DateTimeImmutable
    {
        return $start->modify(sprintf('+%d seconds', self::TOUCH_WINDOW));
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

    private function fileOf(string $deliveryId, string $suffix): string
    {
        // \z, not $, because $ also matches before a trailing newline.
        if (1 !== preg_match('/\A\d+\z/', $deliveryId)) {
            throw DeliveryLockFailed::unnamed($deliveryId);
        }

        $this->makeDirectory();

        return $this->directory.'/'.$deliveryId.$suffix;
    }

    // Opened close-on-exec (mode e), because a job the consumer starts must not inherit the lock and keep a killed consumer's delivery looking alive.
    /**
     * @return resource
     */
    private function exclusivelyLocked(string $lockFile, string $deliveryId): mixed
    {
        for ($open = 1; $open <= self::OPENS; ++$open) {
            $handle = $this->lockedFile($lockFile, $deliveryId);

            if ($this->stillNamed($lockFile, $handle)) {
                return $handle;
            }

            // Opened just before a release removed or replaced it, so the lock taken is on a file nobody else can see: open the name again.
            fclose($handle);
        }

        throw DeliveryLockFailed::unreachable($lockFile);
    }

    /**
     * @return resource
     */
    private function lockedFile(string $lockFile, string $deliveryId): mixed
    {
        $handle = @fopen($lockFile, 'ce');

        if (false === $handle) {
            throw DeliveryLockFailed::unreachable($lockFile);
        }

        $wouldBlock = 0;

        if (!flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
            fclose($handle);

            throw 1 === $wouldBlock ? DeliveryLockFailed::heldElsewhere($deliveryId) : DeliveryLockFailed::unreachable($lockFile);
        }

        return $handle;
    }

    // An unreadable open file or an unreachable directory throws instead of passing for a race; a name that cannot be read in a reachable directory counts as removed, and the bounded opens end a persistent failure.
    /**
     * @param resource $handle
     */
    private function stillNamed(string $lockFile, mixed $handle): bool
    {
        $open = @fstat($handle);

        if (false === $open) {
            fclose($handle);

            throw DeliveryLockFailed::unreachable($lockFile);
        }

        clearstatcache(true, $lockFile);
        $named = @stat($lockFile);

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

    // Read and write (mode +), because the holder reads its own date back before a keepalive; a marker that cannot be opened gives the lock back, so a failed hold leaves nothing held.
    /**
     * @param resource $lock
     *
     * @return resource
     */
    private function openedOrGivenBack(string $marker, string $lockFile, mixed $lock): mixed
    {
        $dating = @fopen($marker, 'c+e');

        if (false === $dating) {
            @unlink($lockFile);
            flock($lock, LOCK_UN);
            fclose($lock);

            throw DeliveryLockFailed::unreachable($marker);
        }

        return $dating;
    }
}
