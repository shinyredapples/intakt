<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

// One process of the chain from a consumer's worker up to the consumer: its PID with the start time that names it.
final readonly class WorkerLevel
{
    public function __construct(
        public int $pid,
        public int $start,
    ) {
    }
}
