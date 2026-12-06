<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use ArrayIterator;
use ArrayObject;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerRateLimited;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use RecursiveArrayIterator;
use RuntimeException;
use stdClass;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection as QueueConnection;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\Serialization\Serializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use UnexpectedValueException;

// The rows are written by a Doctrine transport with the serializer the app configures, so the helper reads what an install really stores.
#[CoversClass(InstanceDatabase::class)]
final class InstanceDatabaseTest extends KernelTestCase
{
    private Connection $connection;

    private SerializerInterface $serializer;

    private DoctrineTransport $queue;

    public function testAMessageOfExactlyTheClassCountsAsQueued(): void
    {
        $this->queue->send(new Envelope(new ScriptedCall(1, 10, 5, 1.0, null)));
        $this->queue->send(new Envelope(new stdClass()));

        self::assertSame(1, $this->records()->queued(ScriptedCall::class));
    }

    public function testAMessageThatOnlyMentionsTheClassNameIsNotQueued(): void
    {
        $this->queue->send(new Envelope(new ArrayObject([ScriptedCall::class => ScriptedCall::class])));

        self::assertSame(0, $this->records()->queued(ScriptedCall::class));
    }

    public function testAMessageOfASubclassIsNotQueuedAsItsParent(): void
    {
        $this->queue->send(new Envelope(new RecursiveArrayIterator()));

        self::assertSame([0, 1], [$this->records()->queued(ArrayIterator::class), $this->records()->queued(RecursiveArrayIterator::class)]);
    }

    public function testAMessageSentAgainWithARedeliveryStampCountsAsRetried(): void
    {
        $this->queue->send(new Envelope(new stdClass(), [new RedeliveryStamp(1)]));
        $this->queue->send(new Envelope(new stdClass()));

        self::assertSame([2, 1], [$this->records()->queued(stdClass::class), $this->records()->retried(stdClass::class)]);
    }

    public function testAMessageThatOnlyMentionsTheStampIsNotRetried(): void
    {
        $this->queue->send(new Envelope(new ArrayObject([RedeliveryStamp::class => 'X-Message-Stamp-'.RedeliveryStamp::class])));

        self::assertSame(0, $this->records()->retried(ArrayObject::class));
    }

    public function testARetriedMessageOfAnotherClassIsNotCounted(): void
    {
        $this->queue->send(new Envelope(new ArrayObject(), [new RedeliveryStamp(1)]));

        self::assertSame(0, $this->records()->retried(stdClass::class));
    }

    public function testAMessageInTheFailureQueueIsNeitherQueuedNorRetried(): void
    {
        new DoctrineTransport(new QueueConnection(['queue_name' => 'failed'], $this->connection), $this->serializer)->send(new Envelope(new stdClass(), [new RedeliveryStamp(0)]));

        self::assertSame([0, 0], [$this->records()->queued(stdClass::class), $this->records()->retried(stdClass::class)]);
    }

    public function testHeadersThatAreNotJsonFailInsteadOfCountingAsNothing(): void
    {
        $this->insertWithHeaders('not json');

        $this->expectException(UnexpectedValueException::class);

        $this->records()->queued(stdClass::class);
    }

    public function testHeadersThatAreAJsonListFail(): void
    {
        $this->insertWithHeaders('["not an object"]');

        $this->expectException(UnexpectedValueException::class);

        $this->records()->retried(stdClass::class);
    }

    public function testHeadersWhoseValueIsNotTextFail(): void
    {
        $this->insertWithHeaders('{"type": 1}');

        $this->expectException(UnexpectedValueException::class);

        $this->records()->queued(stdClass::class);
    }

    public function testABodyTheSerializerCannotDecodeFails(): void
    {
        $this->connection->executeStatement("INSERT INTO messenger_messages (body, headers, queue_name, created_at, available_at) VALUES ('not a message', '[]', 'default', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");

        $this->expectException(UnexpectedValueException::class);

        $this->records()->queued(stdClass::class);
    }

    public function testAMessageOfAClassThatNoLongerExistsFails(): void
    {
        $this->queue->send(new Envelope(new stdClass()));
        $this->connection->executeStatement("UPDATE messenger_messages SET body = REPLACE(body, 'O:8:\\\"stdClass\\\"', 'O:7:\\\"Missing\\\"')");

        $this->expectException(UnexpectedValueException::class);

        $this->records()->queued(stdClass::class);
    }

    public function testARedeliveryStampHeaderKeyCountsAsRetriedWhateverItsValue(): void
    {
        $this->headerQueue()->send(new Envelope(new stdClass(), [new RedeliveryStamp(1)]));
        $this->connection->executeStatement('UPDATE messenger_messages SET headers = ?', [json_encode(['type' => stdClass::class, 'X-Message-Stamp-'.RedeliveryStamp::class => '[]'], JSON_THROW_ON_ERROR)]);

        self::assertSame([1, 1], [$this->records()->queued(stdClass::class), $this->records()->retried(stdClass::class)]);
    }

    public function testATypeHeaderOfASubclassIsNotQueuedAsItsParent(): void
    {
        $this->headerQueue()->send(new Envelope(new RecursiveArrayIterator()));

        self::assertSame([0, 1], [$this->records()->queued(ArrayIterator::class), $this->records()->queued(RecursiveArrayIterator::class)]);
    }

    public function testABodyThatOnlyMentionsTheStampHeaderIsNotRetried(): void
    {
        $this->headerQueue()->send(new Envelope(new stdClass()));
        $this->connection->executeStatement('UPDATE messenger_messages SET body = ?', [json_encode(['X-Message-Stamp-'.RedeliveryStamp::class => '[]', 'type' => ArrayObject::class], JSON_THROW_ON_ERROR)]);

        self::assertSame([1, 0, 0], [$this->records()->queued(stdClass::class), $this->records()->retried(stdClass::class), $this->records()->queued(ArrayObject::class)]);
    }

    public function testAMessageRetriedAfterTheFailureIsRetriedAfterIt(): void
    {
        $this->queue->send(new Envelope(new ReviewWithReviewer('current-reviewer'), [new RedeliveryStamp(1), ErrorDetailsStamp::create(ReviewerRateLimited::after(null))]));

        self::assertTrue($this->records()->reviewerRetriedAfter('current-reviewer', ReviewerRateLimited::class));
    }

    public function testARetryOfAnotherReviewerDoesNotCountForTheCurrentOne(): void
    {
        $this->queue->send(new Envelope(new ReviewWithReviewer('earlier-round-reviewer'), [new RedeliveryStamp(1), ErrorDetailsStamp::create(ReviewerRateLimited::after(null))]));

        self::assertFalse($this->records()->reviewerRetriedAfter('current-reviewer', ReviewerRateLimited::class));
    }

    public function testARetryAfterAnotherFailureDoesNotCount(): void
    {
        $this->queue->send(new Envelope(new ReviewWithReviewer('current-reviewer'), [new RedeliveryStamp(1), ErrorDetailsStamp::create(new RuntimeException('another failure'))]));

        self::assertFalse($this->records()->reviewerRetriedAfter('current-reviewer', ReviewerRateLimited::class));
    }

    public function testARetryWithoutARecordedFailureDoesNotCount(): void
    {
        $this->queue->send(new Envelope(new ReviewWithReviewer('current-reviewer'), [new RedeliveryStamp(1)]));

        self::assertFalse($this->records()->reviewerRetriedAfter('current-reviewer', ReviewerRateLimited::class));
    }

    public function testAFailureStampWithoutARedeliveryIsNotARetry(): void
    {
        $this->queue->send(new Envelope(new ReviewWithReviewer('current-reviewer'), [ErrorDetailsStamp::create(ReviewerRateLimited::after(null))]));

        self::assertFalse($this->records()->reviewerRetriedAfter('current-reviewer', ReviewerRateLimited::class));
    }

    public function testAMessageWrittenWithHeadersIsRetriedAfterItsRecordedFailure(): void
    {
        $this->headerQueue()->send(new Envelope(new ReviewWithReviewer('current-reviewer'), [new RedeliveryStamp(1), ErrorDetailsStamp::create(ReviewerRateLimited::after(null))]));

        self::assertTrue(new InstanceDatabase($this->connection, Serializer::create())->reviewerRetriedAfter('current-reviewer', ReviewerRateLimited::class));
    }

    public function testAReviewersMessageOnTheQueueHoldsThatReviewer(): void
    {
        $this->queue->send(new Envelope(new ReviewWithReviewer('current-reviewer')));

        self::assertTrue($this->records()->holdsReviewer('current-reviewer'));
    }

    public function testAnotherReviewersMessageDoesNotHoldTheCurrentOne(): void
    {
        $this->queue->send(new Envelope(new ReviewWithReviewer('earlier-round-reviewer')));

        self::assertFalse($this->records()->holdsReviewer('current-reviewer'));
    }

    public function testAReviewersMessageInTheFailureQueueDoesNotHoldIt(): void
    {
        new DoctrineTransport(new QueueConnection(['queue_name' => 'failed'], $this->connection), $this->serializer)->send(new Envelope(new ReviewWithReviewer('current-reviewer')));

        self::assertFalse($this->records()->holdsReviewer('current-reviewer'));
    }

    // Still held once a consumer took it, because a consumer killed before it settled the message leaves the row on the queue until it is handed out again.
    public function testAReviewersMessageHandedToAConsumerStillHoldsIt(): void
    {
        $this->queue->send(new Envelope(new ReviewWithReviewer('current-reviewer')));
        iterator_to_array($this->queue->get());

        self::assertTrue($this->records()->holdsReviewer('current-reviewer'));
    }

    public function testAMessageAWorkerTookKeepsTheQueueBusyUntilItIsAcknowledged(): void
    {
        $this->queue->send(new Envelope(new stdClass()));
        $taken = iterator_to_array($this->queue->get());
        $whileRunning = $this->records()->holdsNoMessage();
        array_walk($taken, $this->queue->ack(...));

        self::assertSame([false, true], [$whileRunning, $this->records()->holdsNoMessage()]);
    }

    public function testAMessageInTheFailureQueueLeavesTheQueueEmpty(): void
    {
        new DoctrineTransport(new QueueConnection(['queue_name' => 'failed'], $this->connection), $this->serializer)->send(new Envelope(new stdClass()));

        self::assertTrue($this->records()->holdsNoMessage());
    }

    // The order of the journey's "database is locked": a worker holds the write lock in the transaction of the message it took while the journey's round opening, which read first, tries to write. SQLite refuses that write at once instead of waiting out the busy timeout, because waiting could deadlock; the journey therefore opens its round only once the queue holds no message.
    public function testARoundOpenedOnlyOnAnEmptyQueueNeverMeetsAWorkersWriteLock(): void
    {
        $file = sys_get_temp_dir().'/intakt-instance-database-'.bin2hex(random_bytes(6)).'.db';
        $worker = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $file]);
        $journey = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $file]);

        try {
            $queue = new DoctrineTransport(new QueueConnection([], $worker), $this->serializer);
            $queue->setup();
            $worker->executeStatement('CREATE TABLE verdict (reviewer VARCHAR(36) NOT NULL)');
            $queue->send(new Envelope(new ReviewWithReviewer('current-reviewer')));
            $taken = iterator_to_array($queue->get());
            $worker->beginTransaction();
            $worker->insert('verdict', ['reviewer' => 'current-reviewer']);
            $records = InstanceDatabase::at($file, $this->serializer);

            self::assertFalse($records->holdsNoMessage(), 'the queue counted as empty while a worker still wrote for the message it took');
            self::assertInstanceOf(LockWaitTimeoutException::class, $this->failureOfARoundOpenedOn($journey), 'a round opened during the worker\'s write was not refused at once');

            $worker->commit();
            array_walk($taken, $queue->ack(...));

            self::assertTrue($records->holdsNoMessage());
            self::assertNull($this->failureOfARoundOpenedOn($journey));
        } finally {
            $worker->close();
            $journey->close();
            new Filesystem()->remove($file);
        }
    }

    protected function setUp(): void
    {
        $this->serializer = self::getContainer()->get('messenger.default_serializer');
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->queue = new DoctrineTransport(new QueueConnection([], $this->connection), $this->serializer);
        $this->queue->setup();
    }

    private function records(): InstanceDatabase
    {
        return new InstanceDatabase($this->connection, $this->serializer);
    }

    private function headerQueue(): DoctrineTransport
    {
        return new DoctrineTransport(new QueueConnection([], $this->connection), Serializer::create());
    }

    private function insertWithHeaders(string $headers): void
    {
        $this->queue->send(new Envelope(new stdClass()));
        $this->connection->executeStatement('UPDATE messenger_messages SET headers = ?', [$headers]);
    }

    // Read before the write in one transaction, because the round opening reads the change's last round before it stores the next, and only that order meets SQLite's refusal.
    private function failureOfARoundOpenedOn(Connection $journey): ?LockWaitTimeoutException
    {
        $journey->beginTransaction();

        try {
            $journey->fetchOne('SELECT COUNT(*) FROM verdict');
            $journey->insert('verdict', ['reviewer' => 'next-round-reviewer']);
            $journey->commit();

            return null;
        } catch (LockWaitTimeoutException $refused) {
            $journey->rollBack();

            return $refused;
        }
    }
}
