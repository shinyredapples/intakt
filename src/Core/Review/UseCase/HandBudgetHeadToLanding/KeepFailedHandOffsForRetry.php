<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\HandBudgetHeadToLanding;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\Exception\HandlerFailedException;

// A parallel worker process loses the count RetryFailedHandOff stamped (upstream/messenger-parallel-worker-drops-failure-stamps), and without it every failure counts as the first, so a hand-off that keeps failing would never be parked.
#[AsEventListener(before: SendFailedMessageForRetryListener::class)]
final readonly class KeepFailedHandOffsForRetry
{
    public function __invoke(WorkerMessageFailedEvent $event): void
    {
        $failure = $event->getThrowable();
        $retried = $failure instanceof HandlerFailedException ? array_first($failure->getWrappedExceptions(HandOffRetried::class)) : null;

        if (!$retried instanceof HandOffRetried) {
            return;
        }

        // Compared, because a plain consumer's envelope already carries this count and a second stamp would only repeat it.
        if ($retried->failures->count !== $event->getEnvelope()->last(FailedHandOffs::class)?->count) {
            $event->addStamps($retried->failures);
        }
    }
}
