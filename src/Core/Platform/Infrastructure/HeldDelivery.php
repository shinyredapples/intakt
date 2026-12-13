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

    // Removed while still locked, so no probe that opens the name next takes a file nobody holds for a killed consumer's.
    public function release(): void
    {
        @unlink($this->marker);
        $this->close();
    }

    public function close(): void
    {
        flock($this->handle, LOCK_UN);
        fclose($this->handle);
    }

    public function isAt(string $marker): bool
    {
        return $marker === $this->marker;
    }

    // Whole seconds, as Doctrine stores delivered_at; a time that cannot be read counts as outside, so doubt leaves the row alone.
    public function writtenBetween(DateTimeImmutable $deliveredAt, DateTimeImmutable $now): bool
    {
        $stat = @fstat($this->handle);

        return false !== $stat && $stat['mtime'] >= $deliveredAt->getTimestamp() && $stat['mtime'] <= $now->getTimestamp();
    }
}
