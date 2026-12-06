<?php

declare(strict_types=1);

namespace Intakt\Core\Outage\Contract;

// Carries which interruption of the step it resumes, because a step stays interrupted until a worker takes its resume, and a poll before then must not send a second one.
final readonly class StepResumed
{
    public function __construct(
        public string $step,
        public ?string $session,
        public int $interruption,
    ) {
    }
}
