<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Platform;

use RuntimeException;

// Asks flock() directly instead of a production probe, because no production code reads a delivery's lock before queue recovery lands; flock tells apart open files, so a lock this process holds through another handle reads as held too.
final readonly class DeliveryLockProbe
{
    public function __construct(private string $directory)
    {
    }

    public function heldElsewhere(string $deliveryId): bool
    {
        $marker = $this->directory.'/'.$deliveryId.'.lock';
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
