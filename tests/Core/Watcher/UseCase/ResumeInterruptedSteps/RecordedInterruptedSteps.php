<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\ResumeInterruptedSteps;

use Intakt\Core\Review\Contract\InterruptedStep;
use Intakt\Core\Review\Contract\InterruptedSteps;
use Override;

// Stands in for Review's reviewers: a test lists the waiting steps, and the resumed list shows each resume sent.
final class RecordedInterruptedSteps implements InterruptedSteps
{
    /** @var list<InterruptedStep> */
    public array $resumed = [];

    /**
     * @param list<InterruptedStep> $waiting
     */
    public function __construct(
        public array $waiting = [],
    ) {
    }

    #[Override]
    public function waiting(): array
    {
        return $this->waiting;
    }

    #[Override]
    public function resume(InterruptedStep $step): void
    {
        $this->resumed[] = $step;
    }
}
