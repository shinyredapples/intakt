<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Review\UseCase\RunReviewRound\KeepPendingVerdictForRetry;
use Intakt\Core\Review\UseCase\RunReviewRound\PendingReviewerEnd;
use Intakt\Core\Review\UseCase\RunReviewRound\PendingVerdict;
use Intakt\Core\Review\UseCase\RunReviewRound\RetryVerdictStore;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use Intakt\Core\Review\UseCase\RunReviewRound\VerdictStoreLocked;
use Intakt\Core\Review\UseCase\RunReviewRound\VerdictStoreRetried;
use Intakt\Core\Review\UseCase\RunReviewRound\VerdictStoreStayedLocked;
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

// Symfony's own Worker and parallel strategy, so the message is handled in another process as under messenger:consume --concurrency; that process answers a failure with the envelope it was sent, without the stamps its bus added.
#[CoversClass(KeepPendingVerdictForRetry::class)]
#[CoversClass(VerdictStoreRetried::class)]
#[UsesClass(PendingReviewerEnd::class)]
#[UsesClass(PendingVerdict::class)]
#[UsesClass(RetryVerdictStore::class)]
#[UsesClass(VerdictStoreLocked::class)]
#[UsesClass(VerdictStoreStayedLocked::class)]
final class VerdictStoreRetryInParallelWorkerTest extends TestCase
{
    private MockClock $clock;

    private InMemoryTransport $queue;

    /** @var list<bool> */
    private array $retried = [];

    /** @var list<mixed> */
    private array $stored = [];

    public function testAnAnswerWhoseFirstStoreMeetsALockInAParallelWorkerIsStoredOnRedelivery(): void
    {
        $this->queue->send(new Envelope(new ReviewWithReviewer('locked-once')));

        $this->consumeInAParallelWorker();
        $sentBack = $this->queue->getSent()[1]->all(PendingVerdict::class);
        $this->clock->sleep(1.5);
        $this->consumeInAParallelWorker();

        self::assertEquals([new PendingVerdict(PendingReviewerEnd::failed('the answer of the first delivery'), 'first-attempt')], $sentBack);
        self::assertSame([[true], ['the answer of the first delivery']], [$this->retried, $this->stored]);
        self::assertSame([], $this->queue->get());
    }

    public function testAStoreThatStaysLockedInAParallelWorkerEndsAfterTheTransportsRetries(): void
    {
        $this->queue->send(new Envelope(new ReviewWithReviewer('always-locked')));

        $this->consumeInAParallelWorker();
        $this->clock->sleep(1.5);
        $this->consumeInAParallelWorker();
        $this->clock->sleep(2.5);
        $this->consumeInAParallelWorker();

        self::assertSame([[true, true, false], []], [$this->retried, $this->stored]);
        self::assertSame(2, $this->queue->getSent()[2]->last(PendingVerdict::class)?->stores);
    }

    public function testAnAnswerThatIsAlreadyOnTheMessageIsNotStampedTwice(): void
    {
        $pending = new PendingVerdict(PendingReviewerEnd::failed('the answer'), 'first-attempt');
        $event = $this->failedWith(new Envelope(new ReviewWithReviewer('reviewer'), [$pending]), $pending);

        new KeepPendingVerdictForRetry()($event);

        self::assertCount(1, $event->getEnvelope()->all(PendingVerdict::class));
    }

    public function testAnotherFailureLeavesTheMessageAsItWas(): void
    {
        $envelope = new Envelope(new ReviewWithReviewer('reviewer'));
        $event = new WorkerMessageFailedEvent($envelope, 'async', new HandlerFailedException($envelope, [new RuntimeException('another failure')]));

        new KeepPendingVerdictForRetry()($event);

        self::assertSame($envelope, $event->getEnvelope());
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-22 09:00:00');
        $this->queue = new InMemoryTransport(new PhpSerializer(), $this->clock);
    }

    private function failedWith(Envelope $envelope, PendingVerdict $pending): WorkerMessageFailedEvent
    {
        return new WorkerMessageFailedEvent($envelope, 'async', new HandlerFailedException($envelope, [VerdictStoreRetried::in(1000, $pending)]));
    }

    // One delivery per run, because the in-memory queue hands a message out again until it is settled, and a parallel worker settles it only after the next fetch.
    private function consumeInAParallelWorker(): void
    {
        $parallel = new ParallelExecutionStrategy(__DIR__.'/Fixtures/locked-store-console.php', 2);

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
        $events->addListener(WorkerMessageFailedEvent::class, new KeepPendingVerdictForRetry(), 101);
        $events->addSubscriber(new SendFailedMessageForRetryListener(new ServiceLocator(['async' => fn (): InMemoryTransport => $this->queue]), new ServiceLocator(['async' => static fn (): MultiplierRetryStrategy => $strategy])));
        $events->addListener(WorkerMessageFailedEvent::class, function (WorkerMessageFailedEvent $event): void {
            $this->retried[] = $event->willRetry();
        });
        $events->addListener(WorkerMessageHandledEvent::class, function (WorkerMessageHandledEvent $event): void {
            $this->stored[] = $event->getEnvelope()->last(HandledStamp::class)?->getResult();
        });

        return $events;
    }
}
