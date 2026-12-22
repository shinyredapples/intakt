<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\Exception\HandlerFailedException;

// Under messenger:consume --concurrency the bus runs in another process, which reports a failure with the envelope it was sent and so drops the stamp RetryVerdictStore added (upstream/messenger-parallel-worker-drops-failure-stamps); the answer then arrives only on the exception. Without it the redelivery finds its reviewer still held and waits out the hour of that hold.
#[AsEventListener(before: SendFailedMessageForRetryListener::class)]
final readonly class KeepPendingVerdictForRetry
{
    public function __invoke(WorkerMessageFailedEvent $event): void
    {
        $failure = $event->getThrowable();
        $retried = $failure instanceof HandlerFailedException ? array_first($failure->getWrappedExceptions(VerdictStoreRetried::class)) : null;

        if (!$retried instanceof VerdictStoreRetried) {
            return;
        }

        // Told apart by the count of stores, because each store of the same answer raises it; a plain consumer's envelope already carries this one.
        if ($retried->pending->stores !== $event->getEnvelope()->last(PendingVerdict::class)?->stores) {
            $event->addStamps($retried->pending);
        }
    }
}
