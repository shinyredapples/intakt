<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\Infrastructure;

use RuntimeException;

// A delivery whose lock cannot be taken or read is never handed out or judged, because an unreadable lock must not pass for an abandoned delivery.
final class DeliveryLockFailed extends RuntimeException
{
    // Not a fault but a live delivery of another consumer, because a fetch skips such a row instead of failing.
    public bool $liveElsewhere = false;

    public static function heldElsewhere(string $deliveryId): self
    {
        $failure = new self(sprintf('The queue delivery %s is already held by another consumer.', $deliveryId));
        $failure->liveElsewhere = true;

        return $failure;
    }

    public static function unreachable(string $path): self
    {
        return new self(sprintf('The delivery lock "%s" cannot be reached.', $path));
    }

    public static function claimBusy(string $directory): self
    {
        return new self(sprintf('The fetch claim in "%s" stayed taken by a consumer that is fetching, so no delivery was given back; run the recovery again.', $directory));
    }

    public static function pastKeepaliveCutoff(string $deliveryId): self
    {
        return new self(sprintf('The queue delivery %s is not kept alive: its lock holds no date before the keepalive cutoff, so the row waits for its redeliver timeout.', $deliveryId));
    }

    public static function outsideTouchWindow(string $deliveryId): self
    {
        return new self(sprintf('The queue delivery %s was kept alive, but its lock is not dated: the keepalive took the whole touch window, so the row waits for its redeliver timeout.', $deliveryId));
    }

    public static function unnamed(string $deliveryId): self
    {
        return new self(sprintf('The delivery id "%s" is not a queue row id.', $deliveryId));
    }
}
