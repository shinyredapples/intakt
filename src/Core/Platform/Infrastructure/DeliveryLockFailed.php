<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\Infrastructure;

use RuntimeException;

// A delivery whose lock cannot be taken or read is never handed out or judged, because an unreadable lock must not pass for an abandoned delivery.
final class DeliveryLockFailed extends RuntimeException
{
    public static function heldElsewhere(string $deliveryId): self
    {
        return new self(sprintf('The queue delivery %s is already held by another consumer.', $deliveryId));
    }

    public static function unreachable(string $path): self
    {
        return new self(sprintf('The delivery lock "%s" cannot be reached.', $path));
    }

    public static function unnamed(string $deliveryId): self
    {
        return new self(sprintf('The delivery id "%s" is not a queue row id.', $deliveryId));
    }
}
