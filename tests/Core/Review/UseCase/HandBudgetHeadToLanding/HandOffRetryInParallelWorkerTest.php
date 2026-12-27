<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\HandBudgetHeadToLanding;

use DateTimeImmutable;
use Intakt\Core\Merge\Contract\LandingNotChanged;
use Intakt\Core\Review\UseCase\HandBudgetHeadToLanding\FailedHandOffs;
use Intakt\Core\Review\UseCase\HandBudgetHeadToLanding\HandBudgetHeadToLanding;
use Intakt\Core\Review\UseCase\HandBudgetHeadToLanding\HandOffRetried;
use Intakt\Core\Review\UseCase\HandBudgetHeadToLanding\KeepFailedHandOffsForRetry;
use Intakt\Core\Review\UseCase\HandBudgetHeadToLanding\RetryFailedHandOff;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Execution\ParallelExecutionStrategy;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Worker;

// Symfony's own Worker and parallel strategy, so the message is handled in another process as under messenger:consume --concurrency; that process answers a failure without the stamps its bus added, and a lost count would retry a failing hand-off without end.
#[CoversClass(KeepFailedHandOffsForRetry::class)]
#[CoversClass(HandOffRetried::class)]
#[UsesClass(FailedHandOffs::class)]
#[UsesClass(RetryFailedHandOff::class)]
final class HandOffRetryInParallelWorkerTest extends TestCase
{
    private MockClock $clock;

    private InMemoryTransport $queue;

    /** @var list<bool> */
    private array $retried = [];

    /** @var list<mixed> */
    private array $handedOver = [];

    public function testAHandOffTheLandingQueueRefusedInAParallelWorkerRunsOnRedeliveryWithItsCount(): void
    {
        $this->queue->send($this->handOffOf('refused-once'));

        $this->consumeInAParallelWorker();
        $this->clock->sleep(1.5);
        $this->consumeInAParallelWorker();

        self::assertSame([[true], ['handed over after 1 failure']], [$this->retried, $this->handedOver]);
    }

    public function testAHandOffThatKeepsMeetingALockInAParallelWorkerEndsAfterTheTransportsRetries(): void
    {
        $this->queue->send($this->handOffOf('always-locked'));

        $this->consumeInAParallelWorker();
        $this->clock->sleep(1.5);
        $this->consumeInAParallelWorker();
        $this->clock->sleep(2.5);
        $this->consumeInAParallelWorker();

        self::assertSame([[true, true, false], []], [$this->retried, $this->handedOver]);
        self::assertSame(2, $this->queue->getSent()[2]->last(FailedHandOffs::class)?->count);
    }

    public function testACountThatIsAlreadyOnTheMessageIsNotStampedTwice(): void
    {
        $count = new FailedHandOffs(1);
        $envelope = $this->handOffOf('round')->with($count);
        $retried = HandOffRetried::after(LandingNotChanged::of('alpha', new RuntimeException('refused')), $count, 1000);
        $event = new WorkerMessageFailedEvent($envelope, 'async', new HandlerFailedException($envelope, [$retried]));

        new KeepFailedHandOffsForRetry()($event);

        self::assertCount(1, $event->getEnvelope()->all(FailedHandOffs::class));
    }

    public function testAnotherFailureLeavesTheMessageAsItWas(): void
    {
        $envelope = $this->handOffOf('round');

        foreach ([new RuntimeException('not from a handler'), new HandlerFailedException($envelope, [new RuntimeException('another failure')])] as $failure) {
            $event = new WorkerMessageFailedEvent($envelope, 'async', $failure);

            new KeepFailedHandOffsForRetry()($event);

            self::assertSame($envelope, $event->getEnvelope());
        }
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-22 09:00:00');
        $this->queue = new InMemoryTransport(new PhpSerializer(), $this->clock);
    }

    private function handOffOf(string $round): Envelope
    {
        return new Envelope(new HandBudgetHeadToLanding($round, new DateTimeImmutable('2026-12-22 09:00:00Z')));
    }

    // One delivery per run, because the in-memory queue hands a message out again until it is settled, and a parallel worker settles it only after the next fetch.
    private function consumeInAParallelWorker(): void
    {
        $parallel = new ParallelExecutionStrategy(__DIR__.'/Fixtures/failing-hand-off-console.php', 2);

        try {
            // The bus of this process handles nothing, because the parallel strategy hands every message to a worker process.
            new Worker(
                ['async' => $this->queue],
                new MessageBus(),
                $this->events(),
                clock: $this->clock,
                messageExecutionStrategy: $parallel,
            )->run(['sleep' => 0, 'stop_when_empty' => true]);
        } finally {
            $parallel->shutdown();
        }
    }

    private function events(): EventDispatcher
    {
        $strategy = new MultiplierRetryStrategy(2, 1000, 2, 60000, 0.0);
        $events = new EventDispatcher();
        $events->addSubscriber(new StopWorkerOnMessageLimitListener(1));
        // Above the retry listener's 100, because its attribute asks the container for a place before that listener.
        $events->addListener(WorkerMessageFailedEvent::class, new KeepFailedHandOffsForRetry(), 101);
        $events->addSubscriber(new SendFailedMessageForRetryListener(new ServiceLocator(['async' => fn (): InMemoryTransport => $this->queue]), new ServiceLocator(['async' => static fn (): MultiplierRetryStrategy => $strategy])));
        $events->addListener(WorkerMessageFailedEvent::class, function (WorkerMessageFailedEvent $event): void {
            $this->retried[] = $event->willRetry();
        });
        $events->addListener(WorkerMessageHandledEvent::class, function (WorkerMessageHandledEvent $event): void {
            $this->handedOver[] = $event->getEnvelope()->last(HandledStamp::class)?->getResult();
        });

        return $events;
    }
}
