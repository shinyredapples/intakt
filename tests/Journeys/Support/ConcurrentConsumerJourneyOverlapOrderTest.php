<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Intakt\Tests\Journeys\ConcurrentConsumerJourneyTest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Process\Process;

// The journey's own overlap step, run against two worker processes forced into the order that fails by timing: the second worker takes its message only once the first call ended, or can no longer end because the journey holds the calls. A step that leaves the overlap to the script's weight fails here every time.
#[CoversClass(ConcurrentConsumerJourneyTest::class)]
#[UsesClass(ScriptDirectory::class)]
#[UsesClass(CallRecords::class)]
#[UsesClass(QuietQueue::class)]
#[UsesClass(InstanceDatabase::class)]
final class ConcurrentConsumerJourneyOverlapOrderTest extends TestCase
{
    private const string WORKER = __DIR__.'/Fixtures/scripted-worker.php';

    private string $directory;

    private Connection $queue;

    /** @var list<Process> */
    private array $workers = [];

    public function testTheTwoReviewersOverlapInTwoWorkersEvenWhenTheSecondWorkerTakesItsMessageAsLateAsItCan(): void
    {
        $scripts = new ScriptDirectory($this->directory, new MonotonicClock());

        $this->journeyCalls(Closure::bind(function (TestContainer $app) use ($scripts): void {
            $this->reviewersOfOneRoundOverlap($app, $scripts);
        }, $this->journey(), ConcurrentConsumerJourneyTest::class));

        self::assertSame([0, 0], array_map(static fn (Process $worker): int => $worker->wait(), $this->workers));
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/intakt-journey-overlap-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->directory);
        $this->queue = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->queue->executeStatement('CREATE TABLE messenger_messages (queue_name VARCHAR(190) NOT NULL)');
    }

    protected function tearDown(): void
    {
        array_walk($this->workers, static fn (Process $worker): ?int => $worker->stop(0));
        $this->queue->close();
        new Filesystem()->remove($this->directory);
    }

    private function journey(): ConcurrentConsumerJourneyTest
    {
        return new ConcurrentConsumerJourneyTest('testOneConcurrentConsumerOverlapsReviewersKeepsTheCapStopsAReviewerEndsWithinTheGraceAndIsStartedAgain');
    }

    /**
     * @param ?Closure(TestContainer): void $call
     */
    private function journeyCalls(?Closure $call): void
    {
        $call instanceof Closure ? $call($this->container()) : self::fail('the journey method could not be bound');
    }

    private function container(): TestContainer
    {
        $bus = self::createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback($this->roundOpenedForTwoWorkers(...));
        $services = [
            MessageBusInterface::class => $bus,
            Connection::class => $this->queue,
            SerializerInterface::class => new PhpSerializer(),
        ];
        $app = self::createStub(TestContainer::class);
        $app->method('get')->willReturnCallback(static fn (string $id): object => $services[$id] ?? self::fail('the journey asked for '.$id));

        return $app;
    }

    // Started by the round's opening, because the consumer's two workers can take the round's two reviewer messages only once it is open.
    private function roundOpenedForTwoWorkers(object $message): Envelope
    {
        foreach (['first', 'late'] as $role) {
            $worker = new Process([PHP_BINARY, self::WORKER, $this->directory, $role]);
            $worker->start();
            $this->workers[] = $worker;
        }

        return new Envelope($message, [new HandledStamp('round', 'journey-overlap-order')]);
    }
}
