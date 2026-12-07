<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use DateTimeImmutable;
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
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection as QueueConnection;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

// Two connections to one SQLite file, one a consumer's worker and one the journey, because the journey's "database is locked" needs SQLite's real lock between two connections.
#[CoversClass(QuietQueue::class)]
#[CoversClass(QueueStayedBusy::class)]
#[UsesClass(InstanceDatabase::class)]
final class QuietQueueTest extends TestCase
{
    private string $file;

    private Connection $worker;

    private Connection $journey;

    private DoctrineTransport $queue;

    // Forced in the order that failed the journey, because only then does a worker hold the write lock (in the transaction of the message it took) while the opening, which reads before it writes, is due; SQLite refuses that write at once instead of waiting out its busy timeout, so an opening run at once fails with "database is locked".
    public function testARoundIsOpenedOnlyAfterTheWorkerFinishedTheMessageItWritesFor(): void
    {
        $taken = $this->aWorkerWritingForTheMessageItTook();
        $clock = new FinishingClock(new MockClock('@1000'), 1000.6, function () use ($taken): void {
            $this->worker->commit();
            array_walk($taken, $this->queue->ack(...));
        });

        $opened = $this->quietQueue($clock, 90.0)->opened($this->roundOpening(...));

        self::assertSame('opened', $opened);
        self::assertSame(['current-reviewer', 'next-round-reviewer'], $this->journey->fetchFirstColumn('SELECT reviewer FROM verdict ORDER BY rowid'));
    }

    public function testARoundOnAnEmptyQueueIsOpenedWithoutWaiting(): void
    {
        $clock = new MockClock('@1000');

        $this->quietQueue($clock, 90.0)->opened($this->roundOpening(...));

        self::assertSame(1000.0, (float) $clock->now()->format('U.u'));
    }

    public function testAQueueEmptiedRightAtTheBudgetStillOpensTheRound(): void
    {
        $taken = $this->aWorkerWritingForTheMessageItTook();
        $clock = new FinishingClock(new MockClock('@1000'), 1001.0, function () use ($taken): void {
            $this->worker->commit();
            array_walk($taken, $this->queue->ack(...));
        });

        self::assertSame('opened', $this->quietQueue($clock, 1.0)->opened($this->roundOpening(...)));
    }

    // A budget that is no multiple of the poll, because then a full poll would sleep past the deadline and open the round after it.
    public function testAQueueEmptiedBetweenTwoPollsOpensTheRoundNoLaterThanTheBudget(): void
    {
        $taken = $this->aWorkerWritingForTheMessageItTook();
        $clock = new FinishingClock(new MockClock('@1000'), 1001.1, function () use ($taken): void {
            $this->worker->commit();
            array_walk($taken, $this->queue->ack(...));
        });

        $this->quietQueue($clock, 1.1)->opened($this->roundOpening(...));

        self::assertSame('1001.100000', $clock->now()->format('U.u'));
    }

    public function testAQueueSeenEmptyOnlyAfterASleepPastTheBudgetOpensNoRound(): void
    {
        $taken = $this->aWorkerWritingForTheMessageItTook();
        $clock = self::createStub(ClockInterface::class);
        $clock->method('now')->willReturnOnConsecutiveCalls(new DateTimeImmutable('@1000'), new DateTimeImmutable('@1000'), new DateTimeImmutable('@1002'));
        $clock->method('sleep')->willReturnCallback(function () use ($taken): void {
            $this->worker->commit();
            array_walk($taken, $this->queue->ack(...));
        });

        $this->expectException(QueueStayedBusy::class);

        $this->quietQueue($clock, 1.0)->opened($this->roundOpening(...));
    }

    public function testAQueueStillBusyAfterTheBudgetOpensNoRound(): void
    {
        $this->aWorkerWritingForTheMessageItTook();
        $opened = false;

        try {
            $this->quietQueue(new MockClock('@1000'), 1.0)->opened(static function () use (&$opened): void {
                $opened = true;
            });
            self::fail('a round was opened on a queue that stayed busy');
        } catch (QueueStayedBusy $busy) {
            self::assertSame(['The queue still held a message after 1 seconds, so a worker may still write for an earlier round and no round was opened.', false], [$busy->getMessage(), $opened]);
        }
    }

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir().'/intakt-quiet-queue-'.bin2hex(random_bytes(6)).'.db';
        $this->worker = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->file]);
        $this->journey = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->file]);
        $this->queue = new DoctrineTransport(new QueueConnection([], $this->worker), new PhpSerializer());
        $this->queue->setup();
        $this->worker->executeStatement('CREATE TABLE verdict (reviewer VARCHAR(36) NOT NULL)');
    }

    protected function tearDown(): void
    {
        $this->worker->close();
        $this->journey->close();
        new Filesystem()->remove($this->file);
    }

    /**
     * @return list<Envelope>
     */
    private function aWorkerWritingForTheMessageItTook(): array
    {
        $this->queue->send(new Envelope(new ReviewWithReviewer('current-reviewer')));
        $taken = array_values(iterator_to_array($this->queue->get()));
        $this->worker->beginTransaction();
        $this->worker->insert('verdict', ['reviewer' => 'current-reviewer']);

        return $taken;
    }

    private function quietQueue(ClockInterface $clock, float $budget): QuietQueue
    {
        return new QuietQueue(InstanceDatabase::at($this->file, new PhpSerializer()), $clock, $budget);
    }

    // Read before the write in one transaction, as the round opening reads the change's last round before it stores the next, because only that order meets SQLite's refusal.
    private function roundOpening(): string
    {
        $this->journey->transactional(function (Connection $journey): void {
            $journey->fetchOne('SELECT COUNT(*) FROM verdict');
            $journey->insert('verdict', ['reviewer' => 'next-round-reviewer']);
        });

        return 'opened';
    }
}
