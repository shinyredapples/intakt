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

// One lock file per hold of a delivered queue row, under var/data beside the database, so every consumer on the volume sees the same locks and a lock ends with the process that held it.
final readonly class AsyncDeliveryLocks
{
    // Taken shared by every fetch, so a recovery that takes it exclusively never sees a row Doctrine has handed out before its delivery lock exists.
    public const string CLAIM = 'async-delivery-claim';

    // The bare <id>.lock is the one file per row of the earlier release, whose consumers may still run beside this one: its hold refuses a fetch and keeps recovery away like any other.
    private const string MARKER = '/^(\d+)(?:-[0-9a-f]{16})?\.lock$/';

    public function __construct(
        #[Autowire(param: PlatformServices::ASYNC_DELIVERY_LOCKS)]
        private string $directory,
        private ClockInterface $clock,
    ) {
    }

    public function claimForFetch(): SharedLockInterface
    {
        $claim = $this->claim();
        $claim->acquireRead(true);

        return $claim;
    }

    // Waited for, because a fetch holds the claim only while Doctrine marks its rows and their locks are taken.
    public function claimForRecovery(): SharedLockInterface
    {
        $claim = $this->claim();
        $claim->acquire(true);

        return $claim;
    }

    // Its own file, so a hold never shares a name with another consumer's or a killed one's, and a release removes only its own.
    public function hold(string $deliveryId, DateTimeImmutable $fetchBegunAt): HeldDelivery
    {
        $held = $this->newHold($deliveryId);

        try {
            $held->touch($fetchBegunAt, $this->clock->now());
            $held = $held->movedTo(sprintf('%s/%s-%s.lock', $this->directory, $deliveryId, bin2hex(random_bytes(8))));
            $this->refuseWhileHeldElsewhere($deliveryId, $held);
        } catch (DeliveryLockFailed $failure) {
            $held->release();

            throw $failure;
        }

        return $held;
    }

    /**
     * @return list<string>
     */
    public function deliveriesWithLockFiles(): array
    {
        $markers = $this->markers();

        return array_values(array_unique(array_map($this->deliveryIdOf(...), $markers)));
    }

    // Null once any file of the row is held. Otherwise the locks of its files, but only when one of them was touched within moments after the row's delivered_at and not after now: an older file belongs to an earlier delivery, and the current one may be a live consumer that takes no lock; a later one was written before the clock stepped back, so its order against delivered_at proves nothing.
    /**
     * @return list<HeldDelivery>|null
     */
    public function holdWhenNoConsumerIsAlive(string $deliveryId, DateTimeImmutable $deliveredAt): ?array
    {
        $held = [];

        try {
            foreach ($this->markersOf($deliveryId) as $marker) {
                $lock = $this->exclusiveProbe($marker);

                if (false === $lock) {
                    return $this->closed($held, null);
                }

                if ($lock instanceof HeldDelivery) {
                    $held[] = $lock;
                }
            }
        } catch (DeliveryLockFailed $failure) {
            $this->closed($held, null);

            throw $failure;
        }

        $now = $this->clock->now();
        $current = array_filter($held, static fn (HeldDelivery $probe): bool => $probe->touchedFor($deliveredAt, $now));

        return [] === $current ? $this->closed($held, []) : $held;
    }

    // Only free files go, because a held one is a live consumer's and is removed by its own release.
    public function removeIdle(string $deliveryId): void
    {
        foreach ($this->markersOf($deliveryId) as $marker) {
            $lock = $this->exclusiveProbe($marker);

            if ($lock instanceof HeldDelivery) {
                $lock->release();
            }
        }
    }

    private function claim(): SharedLockInterface
    {
        $this->makeDirectory();

        return new LockFactory(new FlockStore($this->directory))->createLock(self::CLAIM);
    }

    // Before any lock file is opened, read or listed, so an unreachable directory fails instead of reading as a directory nobody holds anything in.
    private function makeDirectory(): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0o700, true) && !is_dir($this->directory)) {
            throw DeliveryLockFailed::unreachable($this->directory);
        }

        if (!is_writable($this->directory) || !is_executable($this->directory)) {
            throw DeliveryLockFailed::unreachable($this->directory);
        }
    }

    // Created exclusively (mode x) under a random name, and opened close-on-exec (mode e), because a job the consumer starts must not inherit the lock and keep a killed consumer's delivery looking alive.
    // The leading dot keeps the file out of every listing until hold() has dated it and moved it to its marker name: a consumer killed in between leaves no file whose creation time could fall in the window of a later retake.
    private function newHold(string $deliveryId): HeldDelivery
    {
        if (1 !== preg_match('/^\d+$/', $deliveryId)) {
            throw DeliveryLockFailed::unnamed($deliveryId);
        }

        $this->makeDirectory();
        $marker = sprintf('%s/.%s-%s.lock', $this->directory, $deliveryId, bin2hex(random_bytes(8)));
        $handle = @fopen($marker, 'xe');

        if (false === $handle) {
            throw DeliveryLockFailed::unreachable($marker);
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            @unlink($marker);

            throw DeliveryLockFailed::unreachable($marker);
        }

        return new HeldDelivery($marker, $handle);
    }

    // Asked shared, so two fetches that look at the same killed consumer's file do not take each other's probe for a live hold.
    private function refuseWhileHeldElsewhere(string $deliveryId, HeldDelivery $own): void
    {
        foreach ($this->markersOf($deliveryId) as $marker) {
            if (!$own->isAt($marker) && $this->heldByAnother($marker)) {
                throw DeliveryLockFailed::heldElsewhere($deliveryId);
            }
        }
    }

    /**
     * @return list<string>
     */
    private function markersOf(string $deliveryId): array
    {
        return array_values(array_filter($this->markers(), fn (string $marker): bool => $this->deliveryIdOf($marker) === $deliveryId));
    }

    /**
     * @return list<string>
     */
    private function markers(): array
    {
        $this->makeDirectory();
        $names = @scandir($this->directory);

        if (false === $names) {
            throw DeliveryLockFailed::unreachable($this->directory);
        }

        return array_values(array_map(
            fn (string $name): string => $this->directory.'/'.$name,
            array_filter($names, static fn (string $name): bool => 1 === preg_match(self::MARKER, $name)),
        ));
    }

    private function deliveryIdOf(string $marker): string
    {
        preg_match(self::MARKER, basename($marker), $parts);

        return $parts[1] ?? throw DeliveryLockFailed::unnamed(basename($marker));
    }

    private function heldByAnother(string $marker): bool
    {
        $handle = $this->opened($marker);

        if (null === $handle) {
            return false;
        }

        $wouldBlock = 0;
        $free = flock($handle, LOCK_SH | LOCK_NB, $wouldBlock);
        fclose($handle);

        return $free ? false : (1 === $wouldBlock ? true : throw DeliveryLockFailed::unreachable($marker));
    }

    // False when another process holds the file, null when it is gone already; mode e, because the probe stays locked while the recovery writes the queue.
    private function exclusiveProbe(string $marker): HeldDelivery|false|null
    {
        $handle = $this->opened($marker);

        if (null === $handle) {
            return null;
        }

        $wouldBlock = 0;

        if (flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
            return new HeldDelivery($marker, $handle);
        }

        fclose($handle);

        return 1 === $wouldBlock ? false : throw DeliveryLockFailed::unreachable($marker);
    }

    // A file removed since the listing was released by its holder; one that is still there but cannot be opened fails, because an unreadable lock must not pass for a free one.
    /**
     * @return resource|null
     */
    private function opened(string $marker): mixed
    {
        $handle = @fopen($marker, 're');

        if (false !== $handle) {
            return $handle;
        }

        clearstatcache(true, $marker);

        if (file_exists($marker)) {
            throw DeliveryLockFailed::unreachable($marker);
        }

        $this->makeDirectory();

        return null;
    }

    // Closed without removing the files, because a recovery that leaves the row alone must not destroy what a later run judges it by.
    /**
     * @template T of list<HeldDelivery>|null
     *
     * @param list<HeldDelivery> $held
     * @param T                  $outcome
     *
     * @return T
     */
    private function closed(array $held, ?array $outcome): ?array
    {
        foreach ($held as $probe) {
            $probe->close();
        }

        return $outcome;
    }
}
