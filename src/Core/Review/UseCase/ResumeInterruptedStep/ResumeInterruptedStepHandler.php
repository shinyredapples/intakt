<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\ResumeInterruptedStep;

use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Core\Review\Contract\ResumeInterruptedStep;
use Intakt\Core\Review\Infrastructure\ResumedInterruptions;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsCommandHandler]
final readonly class ResumeInterruptedStepHandler
{
    public function __construct(
        private MessageBusInterface $commands,
        private ResumedInterruptions $resumed,
    ) {
    }

    // Queued before the row is written, because a failed queue leaves the step waiting for the next poll, while a row written first would hide it for good.
    public function __invoke(ResumeInterruptedStep $resume): void
    {
        $this->commands->dispatch(new ReviewWithReviewer($resume->step->step));
        $this->resumed->record($resume->step);
    }
}
