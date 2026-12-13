<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Platform;

use RuntimeException;

// Asks flock() directly instead of the production probe, so a test reads a lock without the code it tests; flock tells apart open files, so a lock this process holds through another handle reads as held too.
final readonly class DeliveryLockProbe
{
    public function __construct(private string $directory)
    {
    }

    public function heldElsewhere(string $deliveryId): bool
    {
        return array_any($this->markersOf($deliveryId), $this->isHeld(...));
    }

    /**
     * @return list<string>
     */
    public function markersOf(string $deliveryId): array
    {
        $markers = glob($this->directory.'/'.$deliveryId.'-*.lock');

        return false === $markers ? [] : $markers;
    }

    private function isHeld(string $marker): bool
    {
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
