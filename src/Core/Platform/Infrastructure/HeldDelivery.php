<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\Infrastructure;

use DateTimeImmutable;
use Symfony\Component\Messenger\Stamp\NonSendableStampInterface;

// The lock of one delivery, carried on its envelope until the consumer settles it; never sent, because a lock belongs to the process that took it.
final readonly class HeldDelivery implements NonSendableStampInterface
{
    /**
     * @param resource $handle
     */
    public function __construct(private string $marker, private mixed $handle)
    {
    }

    public function touch(DateTimeImmutable $at): void
    {
        if (!@touch($this->marker, $at->getTimestamp())) {
            throw DeliveryLockFailed::unreachable($this->marker);
        }
    }

    // Removed while still locked, so a consumer that opens the name next gets a file nobody else can lock any more.
    public function release(): void
    {
        @unlink($this->marker);
        flock($this->handle, LOCK_UN);
        fclose($this->handle);
    }
}
