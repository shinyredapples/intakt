<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\UseCase\ReviewFlow;

use Intakt\Core\Platform\Contract\AsCommandHandler;
use Symfony\Component\Messenger\MessageBusInterface;

// Runs on the scheduler consumer and only sends the review on as a new message, because a new envelope is routed to the async transport, where the model call gets a queue worker and its retry policy and never holds up the watcher tick.
#[AsCommandHandler]
final readonly class ReviewFlowDueHandler
{
    public function __construct(private MessageBusInterface $commands)
    {
    }

    public function __invoke(ReviewFlowDue $due): void
    {
        $this->commands->dispatch(new ReviewFlow($due->project));
    }
}
