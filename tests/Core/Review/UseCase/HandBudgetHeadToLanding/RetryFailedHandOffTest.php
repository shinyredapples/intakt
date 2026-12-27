<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\HandBudgetHeadToLanding;

use DateTimeImmutable;
use Intakt\Core\Merge\Contract\LandingNotChanged;
use Intakt\Core\Review\Infrastructure\CountedRetries;
use Intakt\Core\Review\UseCase\HandBudgetHeadToLanding\FailedHandOffs;
use Intakt\Core\Review\UseCase\HandBudgetHeadToLanding\HandBudgetHeadToLanding;
use Intakt\Core\Review\UseCase\HandBudgetHeadToLanding\HandOffNotDue;
use Intakt\Core\Review\UseCase\HandBudgetHeadToLanding\HandOffRetried;
use Intakt\Core\Review\UseCase\HandBudgetHeadToLanding\RetryFailedHandOff;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageToFailureTransportListener;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\RecoverableExceptionInterface;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Worker;
use Throwable;

#[CoversClass(RetryFailedHandOff::class)]
#[CoversClass(HandOffRetried::class)]
#[CoversClass(FailedHandOffs::class)]
#[UsesClass(CountedRetries::class)]
#[UsesClass(HandOffNotDue::class)]
final class RetryFailedHandOffTest extends TestCase
{
    public function testAFailedHandOffIsSentBackWithItsCountItsDelayAndItsCause(): void
    {
        $refused = self::refused();

        $failed = $this->failureOf(new Envelope(self::handOff(), [new ReceivedStamp('async'), new FailedHandOffs(1)]), $refused);

        $retried = array_first($failed->getWrappedExceptions());
        self::assertInstanceOf(HandOffRetried::class, $retried);
        self::assertSame([2000, true, $refused], [$retried->getRetryDelay(), $retried->forceRetry(), $retried->getPrevious()]);
        self::assertSame([2], array_map(static fn (FailedHandOffs $failures): int => $failures->count, $failed->getEnvelope()->all(FailedHandOffs::class)));
    }

    public function testABoundedRecoverableFailureMetAfterThreeWaitsIsSentBackRatherThanParked(): void
    {
        $clock = new MockClock('2026-12-22 09:00:00Z');
        $queue = new InMemoryTransport(clock: $clock);
        $parked = new InMemoryTransport(clock: $clock);
        $queue->send(new Envelope(self::handOff(), [new RedeliveryStamp(3)]));
        $strategy = self::strategy();
        $events = new EventDispatcher();
        $events->addSubscriber(new SendFailedMessageForRetryListener(new ServiceLocator(['async' => static fn (): InMemoryTransport => $queue]), new ServiceLocator(['async' => static fn (): MultiplierRetryStrategy => $strategy])));
        $events->addSubscriber(new SendFailedMessageToFailureTransportListener(new ServiceLocator(['async' => static fn (): InMemoryTransport => $parked])));

        new Worker(['async' => $queue], self::busThatFails(self::boundedRecoverable()), $events, clock: $clock)->run(['sleep' => 0, 'stop_when_empty' => true]);

        $sentBack = array_last($queue->getSent());
        self::assertSame([1, 4, []], [$sentBack?->last(FailedHandOffs::class)?->count, $sentBack?->last(RedeliveryStamp::class)?->getRetryCount(), $parked->getSent()]);
    }

    public function testABoundedRecoverableFailureKeepsTheDelayItAsksFor(): void
    {
        $failed = $this->failureOf(new Envelope(self::handOff(), [new ReceivedStamp('async')]), self::boundedRecoverable(5000));

        $retried = array_first($failed->getWrappedExceptions());
        self::assertInstanceOf(HandOffRetried::class, $retried);
        self::assertSame(5000, $retried->getRetryDelay());
    }

    #[DataProvider('failuresOfNoCount')]
    public function testAFailureThatIsNoCountedHandOffKeepsItsOwnException(Envelope $envelope, Throwable $failure): void
    {
        $failed = $this->failureOf($envelope, $failure);

        self::assertSame([$failure], array_values($failed->getWrappedExceptions()));
        self::assertEquals($envelope->last(FailedHandOffs::class), $failed->getEnvelope()->last(FailedHandOffs::class));
    }

    /**
     * @return iterable<string, array{Envelope, Throwable}>
     */
    public static function failuresOfNoCount(): iterable
    {
        $received = new ReceivedStamp('async');

        yield 'a wait' => [new Envelope(self::handOff(), [$received]), HandOffNotDue::whilePublishing('https://github.com/acme/widgets/pull/7')];
        yield 'a recoverable failure that cannot say it forces no retry' => [new Envelope(self::handOff(), [$received]), new class extends RuntimeException implements RecoverableExceptionInterface {
            public function getRetryDelay(): ?int
            {
                return null;
            }
        }];
        yield 'a failure no retry can change' => [new Envelope(self::handOff(), [$received]), new UnrecoverableMessageHandlingException('gone')];
        yield 'a direct call' => [new Envelope(self::handOff()), self::refused()];
        yield 'another message' => [new Envelope(new ReviewWithReviewer('reviewer'), [$received]), self::refused()];
        yield 'a hand-off whose retries are used up' => [new Envelope(self::handOff(), [$received, new FailedHandOffs(2)]), self::refused()];
    }

    private static function refused(): LandingNotChanged
    {
        return LandingNotChanged::of('alpha', new RuntimeException('the queue refused the job'));
    }

    private static function handOff(): HandBudgetHeadToLanding
    {
        return new HandBudgetHeadToLanding('round', new DateTimeImmutable('2026-12-22 09:00:00Z'));
    }

    private static function boundedRecoverable(?int $delay = null): RecoverableMessageHandlingException
    {
        return new RecoverableMessageHandlingException(
            'bounded',
            retryDelay: $delay,
            forceRetry: false,
        );
    }

    private function failureOf(Envelope $envelope, Throwable $failure): HandlerFailedException
    {
        try {
            self::busThatFails($failure)->dispatch($envelope);
        } catch (HandlerFailedException $failed) {
            return $failed;
        }

        self::fail('The failure must reach the worker.');
    }

    private static function busThatFails(Throwable $failure): MessageBus
    {
        $handler = static fn (): never => throw $failure;

        return new MessageBus([new RetryFailedHandOff(new CountedRetries(self::strategy())), new HandleMessageMiddleware(new HandlersLocator(['*' => [$handler]]))]);
    }

    // The bound of config/packages/messenger.yaml, without its jitter, so the delay is exact.
    private static function strategy(): MultiplierRetryStrategy
    {
        return new MultiplierRetryStrategy(2, 1000, 2, 60000, 0.0);
    }
}
