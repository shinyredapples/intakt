<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use Intakt\Plugin\SymfonyAiVendor\Contract\SymfonyAiVendorServices;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\VendorAccountLimit;
use Intakt\Tests\Journeys\ConcurrentConsumerJourneyTest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection as QueueConnection;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Semaphore\SemaphoreFactory;
use Symfony\Component\Semaphore\SemaphoreInterface;
use Symfony\Component\Semaphore\Store\LockStore;

// The journey's own round opening and place taking, called on a container whose workers are forced into the order that failed in CI, because only the journey's code decides whether it waits for them. It names no helper of the journey, so the same file runs against an earlier journey that opened and took its places at once.
#[CoversClass(ConcurrentConsumerJourneyTest::class)]
final class ConcurrentConsumerJourneyOrderTest extends TestCase
{
    private const int CAP = 3;
    // One second, so the journey meets the workers busy and its wait budget is never what ends the test.
    private const int WORKERS_FINISH_AFTER_SECONDS = 1;

    private string $file;

    private Connection $worker;

    private Connection $journey;

    private DoctrineTransport $queue;

    private SemaphoreFactory $semaphores;

    private ?Closure $workersFinish = null;

    public function testTheWorkerKeepsTheWriteLockForAJourneyThatOpensARoundWithoutLookingAtTheQueue(): void
    {
        $taken = $this->aWorkerWritingForTheMessageItTook();
        $this->whenTheWorkersFinish(function () use ($taken): void {
            $this->worker->commit();
            array_walk($taken, $this->queue->ack(...));
        });
        sleep(self::WORKERS_FINISH_AFTER_SECONDS + 1);

        $this->expectException(LockWaitTimeoutException::class);

        $this->container()->get(MessageBusInterface::class)->dispatch(new ReviewWithReviewer('next-round-reviewer'));
    }

    public function testTheWorkersKeepTheirPlacesForAJourneyThatTakesPlacesWithoutLookingAtTheQueue(): void
    {
        $workers = [$this->aHeldPlace(), $this->aHeldPlace()];
        $taken = $this->messagesTakenBy(2);
        $this->whenTheWorkersFinish(function () use ($workers, $taken): void {
            array_walk($workers, static fn (SemaphoreInterface $place): null => $place->release());
            array_walk($taken, $this->queue->ack(...));
        });
        sleep(self::WORKERS_FINISH_AFTER_SECONDS + 1);
        $semaphores = $this->container()->get(SemaphoreFactory::class);
        $key = VendorAccountLimit::semaphoreKey(Provider::Anthropic);
        // Both kept, because a semaphore dropped at once gives its place back.
        $first = $semaphores->createSemaphore($key, self::CAP);
        $second = $semaphores->createSemaphore($key, self::CAP);

        self::assertSame([true, false], [$first->acquire(), $second->acquire()]);
    }

    public function testTheJourneyOpensARoundOnlyAfterTheWorkerFinishedTheMessageItWritesFor(): void
    {
        $taken = $this->aWorkerWritingForTheMessageItTook();
        $this->whenTheWorkersFinish(function () use ($taken): void {
            $this->worker->commit();
            array_walk($taken, $this->queue->ack(...));
        });

        $round = $this->journeyCalls(Closure::bind(fn (TestContainer $app): string => $this->openRound($app), $this->journey(), ConcurrentConsumerJourneyTest::class));

        self::assertSame(['round', ['current-reviewer', 'next-round-reviewer']], [$round, $this->journey->fetchFirstColumn('SELECT reviewer FROM verdict ORDER BY rowid')]);
    }

    public function testTheJourneyTakesThePlacesOnlyAfterTheWorkersOfTheEarlierRoundGaveTheirsBack(): void
    {
        $workers = [$this->aHeldPlace(), $this->aHeldPlace()];
        $taken = $this->messagesTakenBy(2);
        $this->whenTheWorkersFinish(function () use ($workers, $taken): void {
            array_walk($workers, static fn (SemaphoreInterface $place): null => $place->release());
            array_walk($taken, $this->queue->ack(...));
        });

        $held = $this->journeyCalls(Closure::bind(fn (TestContainer $app): array => $this->allPlacesButOne($app), $this->journey(), ConcurrentConsumerJourneyTest::class));

        self::assertCount(self::CAP - 1, $held);
    }

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir().'/intakt-journey-order-'.bin2hex(random_bytes(6)).'.db';
        $this->worker = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->file]);
        $this->journey = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->file]);
        $this->queue = new DoctrineTransport(new QueueConnection([], $this->worker), new PhpSerializer());
        $this->queue->setup();
        $this->worker->executeStatement('CREATE TABLE verdict (reviewer VARCHAR(36) NOT NULL)');
        $this->semaphores = new SemaphoreFactory(new LockStore(new LockFactory(new InMemoryStore())));
        pcntl_async_signals(true);
    }

    protected function tearDown(): void
    {
        pcntl_alarm(0);
        pcntl_signal(SIGALRM, SIG_DFL);

        if ($this->worker->isTransactionActive()) {
            $this->worker->rollBack();
        }

        $this->worker->close();
        $this->journey->close();
        new Filesystem()->remove($this->file);
    }

    /**
     * @return list<Envelope>
     */
    private function aWorkerWritingForTheMessageItTook(): array
    {
        $taken = $this->messagesTakenBy(1);
        $this->worker->beginTransaction();
        $this->worker->insert('verdict', ['reviewer' => 'current-reviewer']);

        return $taken;
    }

    private function aHeldPlace(): SemaphoreInterface
    {
        $place = $this->semaphores->createSemaphore(VendorAccountLimit::semaphoreKey(Provider::Anthropic), self::CAP);
        $place->acquire();

        return $place;
    }

    /**
     * @return list<Envelope>
     */
    private function messagesTakenBy(int $workers): array
    {
        $taken = [];

        for ($worker = 1; $worker <= $workers; ++$worker) {
            $this->queue->send(new Envelope(new ReviewWithReviewer('reviewer-'.$worker)));
            $taken = [...$taken, ...iterator_to_array($this->queue->get(), false)];
        }

        return $taken;
    }

    // Kept until the journey asks for the database it watches the queue on, because a timer started here would let the workers finish during any pause before the journey's call, and an opening that never looks would then pass.
    private function whenTheWorkersFinish(Closure $finish): void
    {
        $this->workersFinish = $finish;
    }

    private function journey(): ConcurrentConsumerJourneyTest
    {
        return new ConcurrentConsumerJourneyTest('testOneConcurrentConsumerOverlapsReviewersKeepsTheCapStopsAReviewerEndsWithinTheGraceAndIsStartedAgain');
    }

    /**
     * @template T
     *
     * @param ?Closure(TestContainer): T $call
     *
     * @return T
     */
    private function journeyCalls(?Closure $call): mixed
    {
        return $call instanceof Closure ? $call($this->container()) : self::fail('the journey method could not be bound');
    }

    private function container(): TestContainer
    {
        $bus = self::createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback($this->roundOpening(...));
        $services = [
            MessageBusInterface::class => $bus,
            Connection::class => $this->journey,
            SerializerInterface::class => new PhpSerializer(),
            SemaphoreFactory::class => $this->semaphores,
        ];
        $app = self::createStub(TestContainer::class);
        $app->method('get')->willReturnCallback(function (string $id) use ($services): object {
            // Only a journey that reads the queue asks for its serializer, so the workers stay busy for one that acts at once.
            if (SerializerInterface::class === $id) {
                $this->workersFinishWhileTheJourneyLooks();
            }

            return $services[$id] ?? self::fail('the journey asked for '.$id);
        });
        $app->method('getParameter')->willReturnCallback(static fn (string $name): int => SymfonyAiVendorServices::ACCOUNT_PARALLEL_CALLS === $name ? self::CAP : self::fail('the journey asked for '.$name));

        return $app;
    }

    // Read before the write in one transaction, as the round opening reads the change's last round before it stores the next, because only that order meets SQLite's refusal.
    private function roundOpening(object $message): Envelope
    {
        $this->journey->transactional(static function (Connection $journey): void {
            $journey->fetchOne('SELECT COUNT(*) FROM verdict');
            $journey->insert('verdict', ['reviewer' => 'next-round-reviewer']);
        });

        return new Envelope($message, [new HandledStamp('round', 'journey-order')]);
    }

    // From an alarm, because the journey's code waits on its own real clock, and the workers must finish while it waits, not before it looks.
    private function workersFinishWhileTheJourneyLooks(): void
    {
        $finish = $this->workersFinish;
        $this->workersFinish = null;

        if (!$finish instanceof Closure) {
            return;
        }

        pcntl_signal(SIGALRM, static function () use ($finish): void {
            $finish();
        });
        pcntl_alarm(self::WORKERS_FINISH_AFTER_SECONDS);
    }
}
