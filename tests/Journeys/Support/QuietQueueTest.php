<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use DateTimeImmutable;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use Intakt\Tests\Journeys\Support\Fixtures\FinishingClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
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
#[CoversClass(QueueRows::class)]
#[UsesClass(InstanceDatabase::class)]
#[UsesClass(QueueReadHook::class)]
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

    // Both sides of the journey's own budget, each emptied by the last sleep, because only the moment of the empty reading may decide between them.
    public function testAQueueSeenEmptyAtExactlyNinetySecondsOpensTheRoundOnce(): void
    {
        $opened = 0;

        $this->quietQueue($this->clockWhoseSleepEmptiesTheQueueAt('1090.000000'), 90.0)->opened(static function () use (&$opened): void {
            ++$opened;
        });

        self::assertSame(1, $opened);
    }

    public function testAQueueSeenEmptyJustAfterNinetySecondsSaysItEmptiedTooLateAndOpensNoRound(): void
    {
        self::assertSame(
            'The queue was seen empty only after 90.001 seconds, later than the 90 it may take, so no round was opened.',
            $this->refusalOf($this->quietQueue($this->clockWhoseSleepEmptiesTheQueueAt('1090.001000'), 90.0)),
        );
    }

    /**
     * @return iterable<string, array{?string, string, string}>
     */
    public static function rowsLeftAtTheBudget(): iterable
    {
        yield 'a delivered row' => ['1970-01-01 00:16:40', '1970-01-01 00:16:40', '1 delivered, 0 available and 0 future'];
        yield 'an available row' => [null, '1970-01-01 00:16:40', '0 delivered, 1 available and 0 future'];
        yield 'a future row' => [null, '1970-01-01 01:00:00', '0 delivered, 0 available and 1 future'];
    }

    #[DataProvider('rowsLeftAtTheBudget')]
    public function testAQueueStillOccupiedAtTheBudgetNamesItsRowsAndItsConsumerAndOpensNoRound(?string $deliveredAt, string $availableAt, string $rows): void
    {
        $this->insertRow($deliveredAt, $availableAt);

        self::assertSame(
            'The queue was still occupied after 90 seconds ('.$rows.' messages; the consumer is still running), so a worker may still write for an earlier round and no round was opened.',
            $this->refusalOf($this->quietQueue(new MockClock('@1000'), 90.0)),
        );
    }

    // The consumer's exit only at the end of the wait, because a state read before it would still say running.
    public function testAnOccupiedQueueNamesHowItsConsumerExitedDuringTheWait(): void
    {
        $this->insertRow(null, '1970-01-01 00:16:40');
        $state = 'is still running';
        $clock = new FinishingClock(new MockClock('@1000'), 1090.0, static function () use (&$state): void {
            $state = 'exited with code 1';
        });
        $queue = new QuietQueue(InstanceDatabase::at($this->file, new PhpSerializer()), $clock, 90.0, static function () use (&$state): string {
            return $state;
        });

        self::assertStringContainsString('(0 delivered, 1 available and 0 future messages; the consumer exited with code 1)', $this->refusalOf($queue));
    }

    // Forced between the last look that finds the message and the count, because a queue drained there is no longer occupied and "0 messages" would name no cause.
    public function testAQueueThatEmptiesBetweenTheLastLookAndTheCountSaysItEmptiedTooLate(): void
    {
        $this->insertRow('1970-01-01 00:16:40', '1970-01-01 00:16:40');
        $clock = new MockClock('@1000');
        $hook = new QueueReadHook(function () use ($clock): void {
            if ((float) $clock->now()->format('U.u') >= 1090.0) {
                $this->worker->executeStatement('DELETE FROM messenger_messages');
                $clock->sleep(0.5);
            }
        });
        $watched = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->file], new Configuration()->setMiddlewares([$hook]));

        self::assertSame(
            'The queue was seen empty only after 90.500 seconds, later than the 90 it may take, so no round was opened.',
            $this->refusalOf(new QuietQueue(new InstanceDatabase($watched, new PhpSerializer()), $clock, 90.0, $this->runningConsumer(...))),
        );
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
        return new QuietQueue(InstanceDatabase::at($this->file, new PhpSerializer()), $clock, $budget, $this->runningConsumer(...));
    }

    private function runningConsumer(): string
    {
        return 'is still running';
    }

    // Its one sleep ends at the given moment and the worker finishes during it, because a real clock can sleep past the deadline and a mock clock never does.
    private function clockWhoseSleepEmptiesTheQueueAt(string $wokenAt): ClockInterface
    {
        $taken = $this->aWorkerWritingForTheMessageItTook();
        $now = new DateTimeImmutable('@1000');
        $clock = self::createStub(ClockInterface::class);
        $clock->method('now')->willReturnCallback(static function () use (&$now): DateTimeImmutable {
            return $now;
        });
        $clock->method('sleep')->willReturnCallback(function () use (&$now, $taken, $wokenAt): void {
            $this->worker->commit();
            array_walk($taken, $this->queue->ack(...));
            $now = new DateTimeImmutable('@'.$wokenAt);
        });

        return $clock;
    }

    // Opens nothing on the way, so a round opened before the refusal fails the test that asks for the text.
    private function refusalOf(QuietQueue $queue): string
    {
        $opened = false;

        try {
            $queue->opened(static function () use (&$opened): void {
                $opened = true;
            });
        } catch (QueueStayedBusy $busy) {
            self::assertFalse($opened);

            return $busy->getMessage();
        }

        self::fail('a round was opened on a queue that was not empty within the budget');
    }

    private function insertRow(?string $deliveredAt, string $availableAt): void
    {
        $this->worker->insert('messenger_messages', ['body' => '{}', 'headers' => '[]', 'queue_name' => 'default', 'created_at' => $availableAt, 'available_at' => $availableAt, 'delivered_at' => $deliveredAt]);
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
