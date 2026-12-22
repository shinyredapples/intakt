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

// Sends a finished reviewer's message back with its answer and its count of stores, so the next delivery stores that answer instead of calling the model again.
#[AsMessageMiddleware(bus: 'command.bus')]
final readonly class RetryVerdictStore implements MiddlewareInterface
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
        $locked = $failed->getWrappedExceptions(VerdictStoreLocked::class);

        if ([] === $locked || !$envelope->last(ReceivedStamp::class) instanceof ReceivedStamp) {
            return $failed;
        }

        $pending = array_first($locked)->pending;
        $delay = $this->retries->delayAfter($pending->stores - 1, $envelope);
        $outcome = null === $delay ? VerdictStoreStayedLocked::after($pending->stores) : VerdictStoreRetried::in($delay, $pending);

        return $this->retries->failedAgain($failed, $pending, static fn (Throwable $wrapped): Throwable => $wrapped instanceof VerdictStoreLocked ? $outcome : $wrapped);
    }
}
