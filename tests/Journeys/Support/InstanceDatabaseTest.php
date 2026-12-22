<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use ArrayIterator;
use ArrayObject;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerRateLimited;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use RecursiveArrayIterator;
use RuntimeException;
use stdClass;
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
#[UsesClass(QueueRows::class)]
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

    // A second apart on both sides of the moment and in another time zone, because the table holds whole seconds in UTC; the row of the failure queue is no message of this queue.
    public function testTheRowsAreCountedAsDeliveredAvailableOrFutureAtTheGivenMoment(): void
    {
        $this->insertRow('default', '2026-12-22 08:59:59', '2026-12-22 08:59:59');
        $this->insertRow('default', '2026-12-22 08:00:00', null);
        $this->insertRow('default', '2026-12-22 09:00:00', null);
        $this->insertRow('default', '2026-12-22 09:00:01', null);
        $this->insertRow('failed', '2026-12-22 08:00:00', null);

        self::assertEquals(new QueueRows(1, 2, 1), $this->records()->rowsAt(new DateTimeImmutable('2026-12-22 10:00:00', new DateTimeZone('Europe/Berlin'))));
    }

    public function testAnEmptyQueueHasNoRowsOfAnyKind(): void
    {
        self::assertTrue($this->records()->rowsAt(new DateTimeImmutable('2026-12-22 09:00:00', new DateTimeZone('UTC')))->areNone());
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

    private function insertRow(string $queue, string $availableAt, ?string $deliveredAt): void
    {
        $this->connection->insert('messenger_messages', ['body' => '{}', 'headers' => '[]', 'queue_name' => $queue, 'created_at' => $availableAt, 'available_at' => $availableAt, 'delivered_at' => $deliveredAt]);
    }

    private function insertWithHeaders(string $headers): void
    {
        $this->queue->send(new Envelope(new stdClass()));
        $this->connection->executeStatement('UPDATE messenger_messages SET headers = ?', [$headers]);
    }
}
