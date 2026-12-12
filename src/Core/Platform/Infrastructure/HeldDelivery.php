<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\Infrastructure;

use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Messenger\Stamp\NonSendableStampInterface;

// Rides on the envelope from receipt to acknowledgement, so the consumer that holds the delivery also ends it; never sent, because a retried or failed envelope goes back to the queue without it.
final readonly class HeldDelivery implements NonSendableStampInterface
{
    /**
     * @param resource $handle
     */
    public function __construct(private string $path, private mixed $handle)
    {
    }

    // Only while held, so a released delivery's path is never made again without its lock.
    public function touch(): void
    {
        if (is_resource($this->handle) && !touch($this->path)) {
            throw new IOException(sprintf('The delivery lock "%s" could not be touched.', $this->path), path: $this->path);
        }
    }

    // Removed before the unlock, so a process that opens the path afterwards makes a new file instead of taking the lock of a delivery that has just ended. Released once, because acknowledgement and rejection both end the delivery.
    public function release(): void
    {
        if (!is_resource($this->handle)) {
            return;
        }

        if (is_file($this->path)) {
            unlink($this->path);
        }

        flock($this->handle, LOCK_UN);
        fclose($this->handle);
    }
}
