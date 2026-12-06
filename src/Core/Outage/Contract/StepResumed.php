<?php

declare(strict_types=1);

namespace Intakt\Core\Outage\Contract;

// The interruption number is the count the step had when it was resumed, because it tells a resume of this wait from one of an earlier wait.
final readonly class StepResumed
{
    public function __construct(
        public string $step,
        public ?string $session,
        public int $interruption,
    ) {
    }
}
