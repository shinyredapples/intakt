<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageMiddleware;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Throwable;

// The worker retries the envelope of the HandlerFailedException, so the count of locked briefs travels with the message; the transport's own retry strategy, asked as if no forced retry came before, decides the bound and the delays, so they are never typed a second time.
#[AsMessageMiddleware(bus: 'command.bus')]
final readonly class RetryLockedBrief implements MiddlewareInterface
{
    public function __construct(
        #[Autowire(service: 'messenger.retry.multiplier_retry_strategy.async')]
        private RetryStrategyInterface $strategy,
    ) {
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

        if ([] === $locked ||!$envelope->last(ReceivedStamp::class) instanceof ReceivedStamp) {
            return $failed;
        }

        $earlier = $envelope->last(LockedBriefs::class)->count ?? 0;
        $alone = new Envelope($envelope->getMessage(), [new RedeliveryStamp($earlier)]);
        $outcome = $this->strategy->isRetryable($alone)
            ? BriefRetried::in($this->strategy->getWaitingTime($alone))
            : BriefStayedLocked::after($earlier + 1, array_first($locked)->attempt);

        return new HandlerFailedException(
            $envelope->withoutAll(LockedBriefs::class)->with(new LockedBriefs($earlier + 1)),
            array_map(static fn (Throwable $wrapped): Throwable => $wrapped instanceof BriefLocked ? $outcome : $wrapped, $failed->getWrappedExceptions()),
        );
    }
}
