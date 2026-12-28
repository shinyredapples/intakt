<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunCatchUp;

use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Core\Platform\Contract\QueuedMessages;
use ReflectionClass;
use Symfony\Component\Messenger\MessageBusInterface;

// Only queues, because the scheduler's process also watches the pull requests, and a review there would hold that up for as long as an hour.
#[AsCommandHandler(handles: QueueCatchUp::class)]
final readonly class QueueCatchUpHandler
{
    public function __construct(
        private QueuedMessages $messages,
        private MessageBusInterface $commands,
    ) {
    }

    // One in the queue at a time, waiting or run by a worker, because a review outlasts many looks and each would leave one more message behind it. That only one review runs is the lock's to keep, never this check's.
    public function __invoke(): void
    {
        $name = new ReflectionClass(RunCatchUp::class)->getShortName();

        if (!$this->messages->holdOneMentioning($name, static fn (object $message): bool => $message instanceof RunCatchUp)) {
            $this->commands->dispatch(new RunCatchUp());
        }
    }
}
