<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Review\UseCase\RunReviewRound\BriefLocked;
use Intakt\Core\Review\UseCase\RunReviewRound\BriefRetried;
use Intakt\Core\Review\UseCase\RunReviewRound\BriefStayedLocked;
use Intakt\Core\Review\UseCase\RunReviewRound\KeepLockedBriefsForRetry;
use Intakt\Core\Review\UseCase\RunReviewRound\LockedBriefs;
use Intakt\Core\Review\UseCase\RunReviewRound\RetryLockedBrief;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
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

// Symfony's own Worker and parallel strategy, so the message is handled in another process as under messenger:consume --concurrency; that process answers a failure without the stamps its bus added, and a lost count would start the reviewer again without end.
#[CoversClass(KeepLockedBriefsForRetry::class)]
#[CoversClass(BriefRetried::class)]
#[CoversClass(BriefStayedLocked::class)]
#[UsesClass(BriefLocked::class)]
#[UsesClass(LockedBriefs::class)]
#[UsesClass(RetryLockedBrief::class)]
final class BriefLockRetryInParallelWorkerTest extends TestCase
{
    private MockClock $clock;

    private InMemoryTransport $queue;

    /** @var list<bool> */
    private array $retried = [];

    /** @var list<BriefStayedLocked> */
    private array $gaveUp = [];

    /** @var list<mixed> */
    private array $reviewed = [];

    public function testAReviewerWhoseBriefMeetsALockInAParallelWorkerRunsOnRedeliveryWithItsCount(): void
    {
        $this->queue->send(new Envelope(new ReviewWithReviewer('locked-once')));

        $this->consumeInAParallelWorker();
        $this->clock->sleep(1.5);
        $this->consumeInAParallelWorker();

        self::assertSame([[true], ['reviewed after 1 locked brief']], [$this->retried, $this->reviewed]);
        self::assertSame([], $this->queue->get());
    }

    public function testABriefThatStaysLockedInAParallelWorkerEndsAfterTheTransportsRetriesWithItsOwnFailure(): void
    {
        $this->queue->send(new Envelope(new ReviewWithReviewer('always-locked')));

        $this->consumeInAParallelWorker();
        $this->clock->sleep(1.5);
        $this->consumeInAParallelWorker();
        $this->clock->sleep(2.5);
        $this->consumeInAParallelWorker();

        self::assertSame([[true, true, false], []], [$this->retried, $this->reviewed]);
        self::assertSame(2, $this->queue->getSent()[2]->last(LockedBriefs::class)?->count);
        // Its own class still, because the listener that blocks the reviewer reads the reason and the attempt from it.
        self::assertCount(1, $this->gaveUp);
    }

    public function testACountThatIsAlreadyOnTheMessageIsNotStampedTwice(): void
    {
        $count = new LockedBriefs(1);
        $envelope = new Envelope(new ReviewWithReviewer('reviewer'), [$count]);
        $event = new WorkerMessageFailedEvent($envelope, 'async', new HandlerFailedException($envelope, [BriefRetried::in(1000, $count)]));

        new KeepLockedBriefsForRetry()($event);

        self::assertCount(1, $event->getEnvelope()->all(LockedBriefs::class));
    }

    public function testAnotherFailureLeavesTheMessageAsItWas(): void
    {
        $envelope = new Envelope(new ReviewWithReviewer('reviewer'));

        foreach ([new RuntimeException('not from a handler'), new HandlerFailedException($envelope, [new RuntimeException('another failure')])] as $failure) {
            $event = new WorkerMessageFailedEvent($envelope, 'async', $failure);

            new KeepLockedBriefsForRetry()($event);

            self::assertSame($envelope, $event->getEnvelope());
        }
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-22 09:00:00');
        $this->queue = new InMemoryTransport(new PhpSerializer(), $this->clock);
    }

    // One delivery per run, because the in-memory queue hands a message out again until it is settled, and a parallel worker settles it only after the next fetch.
    private function consumeInAParallelWorker(): void
    {
        $parallel = new ParallelExecutionStrategy(__DIR__.'/Fixtures/locked-brief-console.php', 2);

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
        $events->addListener(WorkerMessageFailedEvent::class, new KeepLockedBriefsForRetry(), 101);
        $events->addSubscriber(new SendFailedMessageForRetryListener(new ServiceLocator(['async' => fn (): InMemoryTransport => $this->queue]), new ServiceLocator(['async' => static fn (): MultiplierRetryStrategy => $strategy])));
        $events->addListener(WorkerMessageFailedEvent::class, function (WorkerMessageFailedEvent $event): void {
            $failure = $event->getThrowable();
            $this->retried[] = $event->willRetry();
            $this->gaveUp = $failure instanceof HandlerFailedException ? array_values($failure->getWrappedExceptions(BriefStayedLocked::class)) : [];
        });
        $events->addListener(WorkerMessageHandledEvent::class, function (WorkerMessageHandledEvent $event): void {
            $this->reviewed[] = $event->getEnvelope()->last(HandledStamp::class)?->getResult();
        });

        return $events;
    }
}
