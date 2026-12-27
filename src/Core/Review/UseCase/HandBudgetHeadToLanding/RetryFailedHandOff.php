<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\HandBudgetHeadToLanding;

use Intakt\Core\Review\Infrastructure\CountedRetries;
use Symfony\Component\Messenger\Attribute\AsMessageMiddleware;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\RecoverableExceptionInterface;
use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Throwable;

// Gives a hand-off that failed the transport's retries however long it waited before, because one short failure of the landing queue must not park a head that only waited for its verdict.
#[AsMessageMiddleware(bus: 'command.bus')]
final readonly class RetryFailedHandOff implements MiddlewareInterface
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

        if (!$envelope->getMessage() instanceof HandBudgetHeadToLanding || !$envelope->last(ReceivedStamp::class) instanceof ReceivedStamp || !array_any($failed->getWrappedExceptions(), $this->isFailure(...))) {
            return $failed;
        }

        $earlier = $envelope->last(FailedHandOffs::class)->count ?? 0;
        $delay = $this->retries->delayAfter($earlier, $envelope);

        // Left as it is, because Messenger counted each of these failures too, so it has no retry left either and parks the message with its own cause.
        if (null === $delay) {
            return $failed;
        }

        $counted = new FailedHandOffs($earlier + 1);

        return $this->retries->failedAgain($failed, $counted, fn (Throwable $wrapped): Throwable => $this->isFailure($wrapped) ? HandOffRetried::after($wrapped, $counted, $this->askedDelay($wrapped) ?? $delay) : $wrapped);
    }

    // Whatever Messenger would count, not the landing queue's refusal alone, because a database lock met after the waits would find no retry left either. A recoverable failure that forces no retry is counted too.
    private function isFailure(Throwable $wrapped): bool
    {
        if ($wrapped instanceof RecoverableExceptionInterface) {
            return method_exists($wrapped, 'forceRetry') && !$wrapped->forceRetry();
        }

        return !$wrapped instanceof UnrecoverableExceptionInterface;
    }

    // Kept, because Messenger would wait as long as the failure itself asks.
    private function askedDelay(Throwable $wrapped): ?int
    {
        return $wrapped instanceof RecoverableExceptionInterface ? $wrapped->getRetryDelay() : null;
    }
}
