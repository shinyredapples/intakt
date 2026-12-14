<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Platform;

use Intakt\Core\Platform\Infrastructure\AsyncDeliveryLocks;
use RuntimeException;

// Asks flock() directly instead of the recovery's freeHold(), because a test must read a lock without taking it or removing its files; flock tells apart open files, so a lock this process holds through another handle reads as held too.
final readonly class DeliveryLockProbe
{
    public function __construct(private string $directory)
    {
    }

    public static function markerIn(string $directory, string $deliveryId): string
    {
        return $directory.'/'.$deliveryId.AsyncDeliveryLocks::MARKER;
    }

    public static function lockIn(string $directory, string $deliveryId): string
    {
        return $directory.'/'.$deliveryId.AsyncDeliveryLocks::LOCK;
    }

    // Typed out instead of taken from AsyncDeliveryLocks::LOCK, because the workers #4956 released lock <id>.lock whatever this release's constant says, so a renamed lock must fail the compatibility tests.
    public static function earlierReleaseLockIn(string $directory, string $deliveryId): string
    {
        return $directory.'/'.$deliveryId.'.lock';
    }

    public function heldElsewhere(string $deliveryId): bool
    {
        $marker = self::lockIn($this->directory, $deliveryId);
        $handle = @fopen($marker, 're');

        if (false === $handle) {
            clearstatcache(true, $marker);

            return file_exists($marker) ? throw new RuntimeException(sprintf('The lock file "%s" cannot be read.', $marker)) : false;
        }

        try {
            $wouldBlock = 0;

            if (flock($handle, LOCK_SH | LOCK_NB, $wouldBlock)) {
                flock($handle, LOCK_UN);

                return false;
            }

            return 1 === $wouldBlock ? true : throw new RuntimeException(sprintf('The lock file "%s" cannot be locked.', $marker));
        } finally {
            fclose($handle);
        }
    }
}
