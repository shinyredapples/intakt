<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

// One process of the chain from a consumer's worker up to the consumer, kept with the start time because the PID alone may be reused.
final readonly class WorkerLevel
{
    public function __construct(
        public int $pid,
        public int $start,
    ) {
    }
}
