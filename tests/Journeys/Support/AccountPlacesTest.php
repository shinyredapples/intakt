<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use Intakt\Tests\Journeys\Support\Fixtures\FinishingClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection as QueueConnection;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Semaphore\SemaphoreFactory;
use Symfony\Component\Semaphore\SemaphoreInterface;
use Symfony\Component\Semaphore\Store\LockStore;

#[CoversClass(AccountPlaces::class)]
#[CoversClass(AccountPlaceTaken::class)]
#[UsesClass(QuietQueue::class)]
#[UsesClass(InstanceDatabase::class)]
final class AccountPlacesTest extends TestCase
{
    private const string KEY = 'account';
    private const int CAP = 3;

    private string $file;

    private Connection $worker;

    private DoctrineTransport $queue;

    private SemaphoreFactory $semaphores;

    // Forced in the order that failed the cap step, because only then do the earlier round's workers still hold their places after their calls ended, until the messages they handle are done.
    public function testThePlacesAreTakenOnlyAfterTheWorkersOfTheEarlierRoundGaveTheirsBack(): void
    {
        $workers = [$this->aHeldPlace(), $this->aHeldPlace()];
        $taken = $this->messagesTheWorkersTook();
        $clock = new FinishingClock(new MockClock('@1000'), 1000.6, function () use ($workers, $taken): void {
            array_walk($workers, static fn (SemaphoreInterface $place): null => $place->release());
            array_walk($taken, $this->queue->ack(...));
        });

        self::assertCount(self::CAP - 1, $this->accountPlaces($clock)->allButOneOnceQuiet());
    }

    public function testPlacesStillHeldOnAQuietQueueMakeTheJourneyGiveBackEveryPlaceItTook(): void
    {
        $others = [$this->aHeldPlace(), $this->aHeldPlace()];

        try {
            $this->accountPlaces(new MockClock('@1000'))->allButOneOnceQuiet();
            self::fail('the journey held every place but one while other holders kept two');
        } catch (AccountPlaceTaken $taken) {
            self::assertSame('The journey could not hold place 2 of the account\'s 3, so a worker still holds one and every place it held was given back.', $taken->getMessage());
        }

        self::assertSame([true, true], [$this->aPlace()->acquire(), $others[0]->isAcquired()]);
    }

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir().'/intakt-account-places-'.bin2hex(random_bytes(6)).'.db';
        $this->worker = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->file]);
        $this->queue = new DoctrineTransport(new QueueConnection([], $this->worker), new PhpSerializer());
        $this->queue->setup();
        $this->semaphores = new SemaphoreFactory(new LockStore(new LockFactory(new InMemoryStore())));
    }

    protected function tearDown(): void
    {
        $this->worker->close();
        new Filesystem()->remove($this->file);
    }

    private function aHeldPlace(): SemaphoreInterface
    {
        $place = $this->aPlace();
        $place->acquire();

        return $place;
    }

    private function aPlace(): SemaphoreInterface
    {
        return $this->semaphores->createSemaphore(self::KEY, self::CAP);
    }

    /**
     * @return list<Envelope>
     */
    private function messagesTheWorkersTook(): array
    {
        $this->queue->send(new Envelope(new ReviewWithReviewer('first-reviewer')));
        $this->queue->send(new Envelope(new ReviewWithReviewer('second-reviewer')));

        return array_values([...$this->queue->get(), ...$this->queue->get()]);
    }

    private function accountPlaces(ClockInterface $clock): AccountPlaces
    {
        return new AccountPlaces($this->semaphores, self::KEY, self::CAP, new QuietQueue(InstanceDatabase::at($this->file, new PhpSerializer()), $clock, 90.0, static fn (): string => 'is still running'));
    }
}
