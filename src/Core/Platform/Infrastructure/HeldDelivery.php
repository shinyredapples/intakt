<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\Infrastructure;

use DateTimeImmutable;
use Symfony\Component\Messenger\Stamp\NonSendableStampInterface;

// The lock of one delivery, carried on its envelope until the consumer settles it; never sent, because a lock belongs to the process that took it.
final readonly class HeldDelivery implements NonSendableStampInterface
{
    // A consumer touches its file right after Doctrine writes delivered_at, in the same fetch or keepalive. Far below redeliver_timeout, so a retake's delivered_at lies beyond this window of any earlier delivery's file, whatever the clock did since.
    public const int TOUCHED_WITHIN_SECONDS = 10;

    /**
     * @param resource $handle
     */
    public function __construct(private string $marker, private mixed $handle)
    {
    }

    // Dated back to the start of the fetch or keepalive when it comes later than the window after it (a pause, or a forward clock step), because a consumer without locks may have retaken the row by then, in this touch's very second; no retake's delivered_at reaches back to that start.
    public function touch(DateTimeImmutable $begunAt, DateTimeImmutable $now): void
    {
        $elapsed = $now->getTimestamp() - $begunAt->getTimestamp();
        $at = $elapsed >= 0 && $elapsed <= self::TOUCHED_WITHIN_SECONDS ? $now : min($begunAt, $now);

        if (!@touch($this->marker, $at->getTimestamp())) {
            throw DeliveryLockFailed::unreachable($this->marker);
        }
    }

    // Renamed with its lock and its time kept, because rename() moves the open file itself; the old name is gone, so a release removes the new one.
    public function movedTo(string $marker): self
    {
        if (!@rename($this->marker, $marker)) {
            throw DeliveryLockFailed::unreachable($marker);
        }

        return new self($marker, $this->handle);
    }

    // Whole seconds; a time that cannot be read, or one after the start (a clock that stepped back), counts as too old, so doubt stops the touches and leaves the row to redeliver_timeout.
    public function touchedWithin(DateTimeImmutable $begunAt, int $seconds): bool
    {
        $stat = @fstat($this->handle);
        $age = false === $stat ? -1 : $begunAt->getTimestamp() - $stat['mtime'];

        return $age >= 0 && $age < $seconds;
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
    public function touchedFor(DateTimeImmutable $deliveredAt, DateTimeImmutable $now): bool
    {
        $stat = @fstat($this->handle);
        $latest = min($deliveredAt->getTimestamp() + self::TOUCHED_WITHIN_SECONDS, $now->getTimestamp());

        return false !== $stat && $stat['mtime'] >= $deliveredAt->getTimestamp() && $stat['mtime'] <= $latest;
    }
}
