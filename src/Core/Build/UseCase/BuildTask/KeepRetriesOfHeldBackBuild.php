<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

// Messenger counts a forced retry like any other, so without this two hold-backs would leave the build no retry for a short failure after them, and its task would be parked. A worker listener and no bus middleware, because a parallel worker process loses the stamps its bus added (upstream/messenger-parallel-worker-drops-failure-stamps).
#[AsEventListener(before: SendFailedMessageForRetryListener::class)]
final readonly class KeepRetriesOfHeldBackBuild
{
    public function __invoke(WorkerMessageFailedEvent $event): void
    {
        $failure = $event->getThrowable();

        if (!$failure instanceof HandlerFailedException || [] === $failure->getWrappedExceptions(ClaimedBuildHeldBack::class)) {
            return;
        }

        // One less, because the retry listener that runs next adds one, so the message goes back with the count it came with.
        $event->addStamps(new RedeliveryStamp(RedeliveryStamp::getRetryCountFromEnvelope($event->getEnvelope()) - 1));
    }
}
