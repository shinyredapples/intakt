<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// A reviewer an outage interrupted: the step is the reviewer's id, the session the agent's own, and the interruption counts the reviewer's outages so far.
final readonly class InterruptedStep
{
    public function __construct(
        public string $step,
        public ?string $session,
        public int $interruption,
    ) {
    }
}
