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
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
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
        yield 'a failure no retry can change' => [new Envelope(self::handOff(), [$received]), new UnrecoverableMessageHandlingException('gone')];
        yield 'a direct call' => [new Envelope(self::handOff()), self::refused()];
        yield 'another message' => [new Envelope(new ReviewWithReviewer('reviewer'), [$received]), self::refused()];
        yield 'a hand-off whose retries are used up' => [new Envelope(self::handOff(), [$received, new FailedHandOffs(2)]), self::refused()];
    }

    private static function handOff(): HandBudgetHeadToLanding
    {
        return new HandBudgetHeadToLanding('round', new DateTimeImmutable('2026-12-22 09:00:00Z'));
    }

    private static function refused(): LandingNotChanged
    {
        return LandingNotChanged::of('alpha', new RuntimeException('the queue refused the job'));
    }

    private function failureOf(Envelope $envelope, Throwable $failure): HandlerFailedException
    {
        $handler = static fn (): never => throw $failure;
        // The bound of config/packages/messenger.yaml, without its jitter, so the delay is exact.
        $retries = new CountedRetries(new MultiplierRetryStrategy(2, 1000, 2, 60000, 0.0));
        $bus = new MessageBus([new RetryFailedHandOff($retries), new HandleMessageMiddleware(new HandlersLocator(['*' => [$handler]]))]);

        try {
            $bus->dispatch($envelope);
        } catch (HandlerFailedException $failed) {
            return $failed;
        }

        self::fail('The failure must reach the worker.');
    }
}
