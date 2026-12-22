<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Closure;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\StampInterface;
use Throwable;

// Bounds a failure that is retried on a count of its own, because Messenger's count also holds the forced retries of a held or rate-limited delivery; the transport's own retry strategy decides the bound and the delays, so they are never typed a second time.
final readonly class CountedRetries
{
    public function __construct(
        #[Autowire(service: 'messenger.retry.multiplier_retry_strategy.async')]
        private RetryStrategyInterface $strategy,
    ) {
    }

    // Null rather than an exception once the retries are used up, because each caller ends its message with a failure and a reason of its own; otherwise milliseconds.
    public function delayAfter(int $earlier, Envelope $failed): ?int
    {
        $alone = new Envelope($failed->getMessage(), [new RedeliveryStamp($earlier)]);

        return $this->strategy->isRetryable($alone) ? $this->strategy->getWaitingTime($alone) : null;
    }

    // The worker retries the envelope of the HandlerFailedException, so the stamp that holds the count travels with the message.
    /**
     * @param Closure(Throwable): Throwable $outcomeOf
     */
    public function failedAgain(HandlerFailedException $failed, StampInterface $count, Closure $outcomeOf): HandlerFailedException
    {
        return new HandlerFailedException(
            $failed->getEnvelope()->withoutAll($count::class)->with($count),
            array_map($outcomeOf, $failed->getWrappedExceptions()),
        );
    }
}
