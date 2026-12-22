<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Review\Infrastructure\CountedRetries;
use Intakt\Core\Review\UseCase\RunReviewRound\LockedBriefs;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Throwable;

#[CoversClass(CountedRetries::class)]
#[UsesClass(LockedBriefs::class)]
final class CountedRetriesTest extends TestCase
{
    public function testTheStrategyBoundsTheCountedRetriesWhateverMessengerCountedBefore(): void
    {
        $delivery = new Envelope(new stdClass(), [new RedeliveryStamp(9)]);
        $retries = $this->retries();

        self::assertSame([1000, 2000, null], [$retries->delayAfter(0, $delivery), $retries->delayAfter(1, $delivery), $retries->delayAfter(2, $delivery)]);
    }

    public function testTheFailureCarriesOnlyTheNewCountAndKeepsTheOtherStampsAndCauses(): void
    {
        $other = new LogicException('another handler failed');
        $outcome = new RuntimeException('retried');
        $received = new Envelope(new stdClass(), [new ReceivedStamp('async'), new LockedBriefs(1)]);
        $failed = new HandlerFailedException($received, ['counted' => new RuntimeException('locked'), 'other' => $other]);

        $again = $this->retries()->failedAgain($failed, new LockedBriefs(2), static fn (Throwable $wrapped): Throwable => $wrapped === $other ? $wrapped : $outcome);

        self::assertEquals([new LockedBriefs(2)], $again->getEnvelope()->all(LockedBriefs::class));
        self::assertCount(1, $again->getEnvelope()->all(ReceivedStamp::class));
        self::assertSame(['counted' => $outcome, 'other' => $other], $again->getWrappedExceptions());
    }

    // Without jitter, so the delays are exact.
    private function retries(): CountedRetries
    {
        return new CountedRetries(new MultiplierRetryStrategy(
            maxRetries: 2,
            delayMilliseconds: 1000,
            multiplier: 2,
            jitter: 0,
        ));
    }
}
