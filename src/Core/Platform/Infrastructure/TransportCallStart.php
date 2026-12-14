<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\Infrastructure;

use DateTimeImmutable;

// Both clocks, because the monotonic reading alone cannot bound how far a date written after the call lands from the delivered_at the transport wrote during it when the wall clock steps forward.
final readonly class TransportCallStart
{
    public function __construct(
        public DateTimeImmutable $monotonic,
        public DateTimeImmutable $wall,
    ) {
    }
}
