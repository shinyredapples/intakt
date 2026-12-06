<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Closure;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use Intakt\Plugin\SymfonyAiVendor\Contract\SymfonyAiVendorServices;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\VendorAccountLimit;
use Intakt\Tests\Journeys\ConcurrentConsumerJourneyTest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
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
#[UsesClass(QueueReadHook::class)]
final class ConcurrentConsumerJourneyOrderTest extends TestCase
{
    private const int CAP = 3;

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

        self::assertSame([true, false], $this->twoMorePlacesTakenOn($this->container()));
    }

    // Paused for seconds after the journey asked for the queue's services, because a journey that only looks those up and then acts has still not read the queue, so neither a lookup nor a timer may free the workers.
    public function testTheWorkersStayBusyForAJourneyThatAsksForTheQueuesServicesPausesAndActs(): void
    {
        $taken = [...$this->messagesTakenBy(1), ...$this->aWorkerWritingForTheMessageItTook()];
        $workers = [$this->aHeldPlace(), $this->aHeldPlace()];
        $this->whenTheWorkersFinish(function () use ($taken, $workers): void {
            $this->worker->commit();
            array_walk($workers, static fn (SemaphoreInterface $place): null => $place->release());
            array_walk($taken, $this->queue->ack(...));
        });
        $app = $this->container();
        $app->get(SerializerInterface::class);
        $app->get(Connection::class);
        sleep(2);

        self::assertSame([true, true, false], [$this->openingRefused($app), ...$this->twoMorePlacesTakenOn($app)]);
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
        $this->journey = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->file], new Configuration()->setMiddlewares([new QueueReadHook($this->workersFinishOnceTheJourneySeesTheirMessages(...))]));
        $this->queue = new DoctrineTransport(new QueueConnection([], $this->worker), new PhpSerializer());
        $this->queue->setup();
        $this->worker->executeStatement('CREATE TABLE verdict (reviewer VARCHAR(36) NOT NULL)');
        $this->semaphores = new SemaphoreFactory(new LockStore(new LockFactory(new InMemoryStore())));
    }

    protected function tearDown(): void
    {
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

    // Kept until the journey's own presence query finds their messages on the queue (QueueReadHook), because a timer or a service lookup would let the workers finish during a pause, and an opening that never looks would then pass.
    private function whenTheWorkersFinish(Closure $finish): void
    {
        $this->workersFinish = $finish;
    }

    /**
     * @return array{bool, bool}
     */
    private function twoMorePlacesTakenOn(TestContainer $app): array
    {
        $semaphores = $app->get(SemaphoreFactory::class);
        $key = VendorAccountLimit::semaphoreKey(Provider::Anthropic);
        // Both kept, because a semaphore dropped at once gives its place back.
        $first = $semaphores->createSemaphore($key, self::CAP);
        $second = $semaphores->createSemaphore($key, self::CAP);

        return [$first->acquire(), $second->acquire()];
    }

    private function openingRefused(TestContainer $app): bool
    {
        try {
            $app->get(MessageBusInterface::class)->dispatch(new ReviewWithReviewer('next-round-reviewer'));
        } catch (LockWaitTimeoutException) {
            return true;
        }

        return false;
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
        $app->method('get')->willReturnCallback(static fn (string $id): object => $services[$id] ?? self::fail('the journey asked for '.$id));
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

    // Once, synchronously and before the journey gets the answer that still lists the messages, because only its next look may find the queue empty; that proves it waited for the workers.
    private function workersFinishOnceTheJourneySeesTheirMessages(): void
    {
        $finish = $this->workersFinish;
        $this->workersFinish = null;

        if ($finish instanceof Closure) {
            $finish();
        }
    }
}
