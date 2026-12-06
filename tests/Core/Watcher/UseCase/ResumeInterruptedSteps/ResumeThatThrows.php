<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\ResumeInterruptedSteps;

use Intakt\Core\Review\Contract\InterruptedStep;
use Intakt\Core\Review\Contract\InterruptedSteps;
use Override;
use RuntimeException;

// Fails the resume, because only a failure after outage_ended was written shows whether the poll rolls that row back.
final readonly class ResumeThatThrows implements InterruptedSteps
{
    #[Override]
    public function waiting(): array
    {
        return [new InterruptedStep('reviewer-1', 'session-1', 1)];
    }

    #[Override]
    public function resume(InterruptedStep $step): void
    {
        throw new RuntimeException('the queue is down');
    }
}
