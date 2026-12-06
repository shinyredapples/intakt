<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

// Queued again instead of thrown, because a thrown wait goes through Messenger's retry, whose delay grows and whose last failure blocks the reviewer.
final readonly class StartGateWait
{
    public function __construct(
        private ReviewerLeases $leases,
        private MessageBusInterface $commands,
    ) {
    }

    // Not queued for an interrupted reviewer, because a delayed copy of its resume would wait out the delay after the next passing check, which alone resumes it.
    public function wait(ReviewWithReviewer $command): void
    {
        if ($this->leases->recordInterruptedAgain($command->reviewerId)) {
            return;
        }

        $this->commands->dispatch($command, [new DelayStamp(ReviewWithReviewerHandler::START_WAIT_SECONDS * 1000)]);
    }
}
