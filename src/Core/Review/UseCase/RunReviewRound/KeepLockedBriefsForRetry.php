<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\Exception\HandlerFailedException;

// For the reason KeepPendingVerdictForRetry gives: a parallel worker process loses the count RetryLockedBrief stamped, and without it every locked brief counts as the first, so the reviewer would start again without end.
#[AsEventListener(before: SendFailedMessageForRetryListener::class)]
final readonly class KeepLockedBriefsForRetry
{
    public function __invoke(WorkerMessageFailedEvent $event): void
    {
        $failure = $event->getThrowable();
        $retried = $failure instanceof HandlerFailedException ? array_first($failure->getWrappedExceptions(BriefRetried::class)) : null;

        if (!$retried instanceof BriefRetried) {
            return;
        }

        // Compared, because a plain consumer's envelope already carries this count and a second stamp would only repeat it.
        if ($retried->locked->count !== $event->getEnvelope()->last(LockedBriefs::class)?->count) {
            $event->addStamps($retried->locked);
        }
    }
}
