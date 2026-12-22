<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Review\Infrastructure\CountedRetries;
use Symfony\Component\Messenger\Attribute\AsMessageMiddleware;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Throwable;

// Sends a reviewer that met a lock before its model was asked back with its count of such locks, because the lock passes and nothing was paid for.
#[AsMessageMiddleware(bus: 'command.bus')]
final readonly class RetryLockedBrief implements MiddlewareInterface
{
    public function __construct(private CountedRetries $retries)
    {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        try {
            return $stack->next()->handle($envelope, $stack);
        } catch (HandlerFailedException $failed) {
            throw $this->sentBack($failed);
        }
    }

    // Only on a worker, because a direct call has no queue that could bring the message back.
    private function sentBack(HandlerFailedException $failed): HandlerFailedException
    {
        $envelope = $failed->getEnvelope();
        $locked = $failed->getWrappedExceptions(BriefLocked::class);

        if ([] === $locked || !$envelope->last(ReceivedStamp::class) instanceof ReceivedStamp) {
            return $failed;
        }

        $earlier = $envelope->last(LockedBriefs::class)->count ?? 0;
        $counted = new LockedBriefs($earlier + 1);
        $delay = $this->retries->delayAfter($earlier, $envelope);
        $outcome = null === $delay ? BriefStayedLocked::after($counted->count, array_first($locked)->conversationId) : BriefRetried::in($delay, $counted);

        return $this->retries->failedAgain($failed, $counted, static fn (Throwable $wrapped): Throwable => $wrapped instanceof BriefLocked ? $outcome : $wrapped);
    }
}
