<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Psr\Log\LoggerInterface;
use ReflectionProperty;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageToFailureTransportListener;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Uid\Uuid;
use Throwable;

// After the retry listener, because willRetry() is only decided there; before the message is parked, so the reviewer is blocked in the same step that parks it.
#[AsEventListener(before: SendFailedMessageToFailureTransportListener::class, after: SendFailedMessageForRetryListener::class)]
final readonly class BlockReviewerOfFailedMessage
{
    public function __construct(
        private ReviewerLeases $leases,
        private ReviewRounds $rounds,
        private EndedRoundCheckouts $checkouts,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(WorkerMessageFailedEvent $event): void
    {
        $message = $event->getEnvelope()->getMessage();

        if ($event->willRetry() || !$message instanceof ReviewWithReviewer) {
            return;
        }

        // A body written by a release whose class had another shape decodes without a reviewer id; reading it would throw out of the listener and stop the worker before the message is parked.
        if (!new ReflectionProperty($message, 'reviewerId')->isInitialized($message)) {
            $this->logger->error('A failed reviewer message names no reviewer; its message stays in the failure transport.');

            return;
        }

        try {
            $roundId = $this->blocked($message->reviewerId, $event);
            // Boundary: logs every failure instead of throwing because the worker does not catch what a failure listener throws, so it would stop before parking the message.
        } catch (Throwable $failure) {
            $this->logger->error('The reviewer of a failed message was not blocked; its message stays in the failure transport.', ['reviewer' => $message->reviewerId, 'exception' => $failure]);

            return;
        }

        $this->rounds->completeWhenEveryReviewerIsIn($roundId);
        $this->checkouts->discardOnceDone($message->reviewerId);
    }

    // A lock that outlasted its retries names its own reason, because it tells a reviewer that finished from one whose model was never asked; any other failure keeps the general one.
    private function blocked(string $reviewerId, WorkerMessageFailedEvent $event): Uuid
    {
        $failure = $event->getThrowable();
        $causes = $failure instanceof HandlerFailedException ? $failure->getWrappedExceptions() : [$failure];
        $brief = array_find($causes, static fn (Throwable $cause): bool => $cause instanceof BriefStayedLocked);

        if ($brief instanceof BriefStayedLocked) {
            return $this->leases->recordBriefStayedLocked($reviewerId, $brief);
        }

        $storeStayedLocked = array_any($causes, static fn (Throwable $cause): bool => $cause instanceof VerdictStoreStayedLocked);

        return $this->leases->recordBlocked($reviewerId, $storeStayedLocked ? VerdictStoreStayedLocked::REASON : ReviewerLeases::MESSAGE_FAILED, $event->getEnvelope()->last(PendingVerdict::class));
    }
}
