<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

// Queued again instead of thrown, because a thrown wait goes through Messenger's retry, whose delay grows and whose last failure blocks the reviewer.
final readonly class StartGateWait
{
    // Fixed, because an outage is a wait and not a failure: the wait never grows, and the gate is asked again on each delivery.
    public const int START_WAIT_SECONDS = 60;

    public function __construct(
        private ReviewerLeases $leases,
        private MessageBusInterface $commands,
    ) {
    }

    public function waitFor(ReviewWithReviewer $command): void
    {
        // Counted as a new interruption and not queued, because the resume poll sends one resume per interruption on its next passing check, and a delayed copy per refusal would pile up while the network flaps.
        if ($this->leases->recordInterruptedAgain($command->reviewerId)) {
            return;
        }

        $this->commands->dispatch($command, [new DelayStamp(self::START_WAIT_SECONDS * 1000)]);
    }
}
