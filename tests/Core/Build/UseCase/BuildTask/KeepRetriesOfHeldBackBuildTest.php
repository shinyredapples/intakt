<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\BuildTask;

use DateTimeImmutable;
use Intakt\Core\Budget\Contract\ReviewAdmissionClosed;
use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Core\Build\UseCase\BuildTask\ClaimedBuildHeldBack;
use Intakt\Core\Build\UseCase\BuildTask\ClaimedBuildStillRunning;
use Intakt\Core\Build\UseCase\BuildTask\KeepRetriesOfHeldBackBuild;
use Intakt\Kernel;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Worker;
use Throwable;

#[CoversClass(KeepRetriesOfHeldBackBuild::class)]
#[CoversClass(ClaimedBuildHeldBack::class)]
#[UsesClass(BuildClaimedTask::class)]
#[UsesClass(ClaimedBuildStillRunning::class)]
#[UsesClass(Kernel::class)]
#[UsesClass(ReviewAdmissionClosed::class)]
final class KeepRetriesOfHeldBackBuildTest extends KernelTestCase
{
    // Hold-backs before, between and after the failures, because each of those places could use up a retry or give one back.
    public function testHoldBacksNeitherUseUpNorAddToTheTransportsTwoRetries(): void
    {
        $failure = new RuntimeException('The database is locked.');

        [$retried, $delays] = $this->deliveriesThatEndWith([self::heldBack(), self::heldBack(), self::heldBack(), $failure, self::heldBack(), $failure, self::heldBack(), $failure]);

        self::assertSame([true, true, true, true, true, true, true, false], $retried);
        self::assertSame([10_000, 10_000, 10_000, 1000, 10_000, 2000, 10_000], $delays);
    }

    #[DataProvider('otherFailures')]
    public function testAnyOtherFailureLeavesTheMessageAsItWas(Throwable $failure): void
    {
        $envelope = new Envelope(self::claimed());
        $event = new WorkerMessageFailedEvent($envelope, 'async', $failure);

        new KeepRetriesOfHeldBackBuild()($event);

        self::assertSame($envelope, $event->getEnvelope());
    }

    /**
     * @return iterable<string, array{Throwable}>
     */
    public static function otherFailures(): iterable
    {
        yield 'a failure from outside a handler' => [new RuntimeException('not from a handler')];
        yield 'an ordinary failure of the handler' => [new HandlerFailedException(new Envelope(self::claimed()), [new RuntimeException('The database is locked.')])];
        yield 'a copy of a running build' => [new HandlerFailedException(new Envelope(self::claimed()), [ClaimedBuildStillRunning::of(self::claimed())])];
    }

    public function testTheContainerRunsItBeforeTheRetryIsDecided(): void
    {
        $events = self::getContainer()->get(EventDispatcherInterface::class);
        self::assertInstanceOf(EventDispatcherInterface::class, $events);
        $expected = [KeepRetriesOfHeldBackBuild::class, SendFailedMessageForRetryListener::class];

        $order = array_map(static fn (mixed $listener): string => get_debug_type(is_array($listener) ? $listener[0] : $listener), $events->getListeners(WorkerMessageFailedEvent::class));

        self::assertSame($expected, array_values(array_intersect($order, $expected)));
    }

    private static function heldBack(): ClaimedBuildHeldBack
    {
        return ClaimedBuildHeldBack::because(self::claimed(), ReviewAdmissionClosed::byADeploy());
    }

    private static function claimed(): BuildClaimedTask
    {
        return new BuildClaimedTask('alpha', 7, 1, new DateTimeImmutable('2026-12-15T09:00:00Z'));
    }

    /**
     * @param non-empty-list<Throwable> $failures
     *
     * @return array{list<bool>, list<int|null>}
     */
    private function deliveriesThatEndWith(array $failures): array
    {
        $clock = new MockClock('2026-12-15T10:00:00Z');
        $queue = new InMemoryTransport(clock: $clock);
        $queue->send(new Envelope(self::claimed()));
        $retried = [];
        // The bound of config/packages/messenger.yaml, without its jitter, so the delays are exact.
        $strategy = new MultiplierRetryStrategy(2, 1000, 2, 60_000, 0.0);
        $events = new EventDispatcher();
        // Above the retry listener's 100, because its attribute asks the container for a place before that listener.
        $events->addListener(WorkerMessageFailedEvent::class, new KeepRetriesOfHeldBackBuild(), 101);
        $events->addSubscriber(new SendFailedMessageForRetryListener(new ServiceLocator(['async' => static fn (): InMemoryTransport => $queue]), new ServiceLocator(['async' => static fn (): MultiplierRetryStrategy => $strategy])));
        $events->addListener(WorkerMessageFailedEvent::class, static function (WorkerMessageFailedEvent $event) use (&$retried): void {
            $retried[] = $event->willRetry();
        });
        $deliveries = 0;
        $handler = static function () use ($failures, &$deliveries): never {
            throw $failures[$deliveries++];
        };
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator(['*' => [$handler]]))]);

        foreach ($failures as $ignored) {
            new Worker(['async' => $queue], $bus, $events, clock: $clock)->run(['sleep' => 0, 'stop_when_empty' => true]);
            $clock->sleep(60);
        }

        return [$retried, array_values(array_map(static fn (Envelope $sent): ?int => $sent->last(DelayStamp::class)?->getDelay(), array_slice($queue->getSent(), 1)))];
    }
}
