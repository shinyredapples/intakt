<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\UseCase\CheckMovedMains;

use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Core\Platform\Contract\QueuedMessages;
use ReflectionClass;
use Symfony\Component\Messenger\MessageBusInterface;

// Only queues, because the scheduler's process also watches the pull requests, and a fetch or a check there would hold that up.
#[AsCommandHandler(handles: QueueMainChecks::class)]
final readonly class QueueMainChecksHandler
{
    public function __construct(
        private QueuedMessages $messages,
        private MessageBusInterface $commands,
    ) {
    }

    // One in the queue at a time, waiting or run by a worker, because busy workers would otherwise come back to a pile of looks that each fetch every mirror.
    public function __invoke(): void
    {
        $name = new ReflectionClass(CheckMovedMains::class)->getShortName();

        if (!$this->messages->holdOneMentioning($name, static fn (object $message): bool => $message instanceof CheckMovedMains)) {
            $this->commands->dispatch(new CheckMovedMains());
        }
    }
}
