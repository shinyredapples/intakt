<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\Infrastructure;

use DateTimeImmutable;

// Both clocks read before a transport call: the monotonic reading bounds how long the call took, the wall reading how far the date written after it can be from the delivered_at the transport wrote during it.
final readonly class TransportCallStart
{
    public function __construct(
        public DateTimeImmutable $monotonic,
        public DateTimeImmutable $wall,
    ) {
    }
}
