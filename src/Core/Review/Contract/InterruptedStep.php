<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// The interruption count goes with the step, because a step interrupted again after a resume is a new wait that needs its own resume.
final readonly class InterruptedStep
{
    public function __construct(
        public string $step,
        public ?string $session,
        public int $interruption,
    ) {
    }
}
