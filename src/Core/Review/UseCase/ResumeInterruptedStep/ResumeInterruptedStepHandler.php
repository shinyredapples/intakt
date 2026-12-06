<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\ResumeInterruptedStep;

use Doctrine\DBAL\Connection;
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
        private Connection $connection,
    ) {
    }

    // One transaction with the Doctrine queue, so a queued resume and its step_resumed row commit together: a failure of either leaves the step waiting for the next poll, and neither is left without the other.
    public function __invoke(ResumeInterruptedStep $resume): void
    {
        $this->connection->transactional(function () use ($resume): void {
            // Asked again here, because the step was read before the poll's earlier resumes ran.
            if ($this->resumed->has($resume->step)) {
                return;
            }

            $this->commands->dispatch(new ReviewWithReviewer($resume->step->step));
            $this->resumed->record($resume->step);
        });
    }
}
