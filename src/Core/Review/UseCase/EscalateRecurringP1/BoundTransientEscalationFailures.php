<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\EscalateRecurringP1;

use Intakt\Core\Review\Infrastructure\CountedRetries;
use Symfony\Component\Messenger\Attribute\AsMessageMiddleware;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\DispatchOnFailureStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Throwable;

// Counts the transient failures of an escalation's call apart from its forced retries, because a provider that keeps failing must park the escalation, while a busy account or a rate limit is only waited for.
#[AsMessageMiddleware(bus: 'command.bus')]
final readonly class BoundTransientEscalationFailures implements MiddlewareInterface
{
    public function __construct(private CountedRetries $retries)
    {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        try {
            return $stack->next()->handle($this->stamped($envelope), $stack);
        } catch (HandlerFailedException $failed) {
            throw $this->counted($failed);
        }
    }

    // An escalation queued before its failure stamp existed gets it on receipt, so its parking is still recorded after an upgrade.
    private function stamped(Envelope $envelope): Envelope
    {
        $message = $envelope->getMessage();

        if (!$message instanceof EscalateRecurringP1 || $envelope->last(DispatchOnFailureStamp::class) instanceof DispatchOnFailureStamp) {
            return $envelope;
        }

        return $envelope->with(RecordFailedEscalation::onFailureOf($message));
    }

    private function counted(HandlerFailedException $failed): HandlerFailedException
    {
        $envelope = $failed->getEnvelope();
        $received = $envelope->last(ReceivedStamp::class);
        $isTransient = static fn (Throwable $wrapped): bool => $wrapped instanceof EscalationLimited && !$wrapped->forceRetry();

        if (!$envelope->getMessage() instanceof EscalateRecurringP1 || !$received instanceof ReceivedStamp) {
            return $failed;
        }

        if (!array_any($failed->getWrappedExceptions(), $isTransient)) {
            return $failed;
        }

        $earlier = $envelope->last(TransientEscalationFailures::class)->count ?? 0;
        $delay = $this->retries->delayAfter($earlier, $envelope);
        $outcome = null === $delay
            ? new UnrecoverableMessageHandlingException(sprintf('The provider failed the escalation review\'s call %d times; the escalation is parked.', $earlier + 1))
            : EscalationLimited::retriedIn($delay);

        return $this->retries->failedAgain($failed, new TransientEscalationFailures($earlier + 1), static fn (Throwable $wrapped): Throwable => $isTransient($wrapped) ? $outcome : $wrapped);
    }
}
