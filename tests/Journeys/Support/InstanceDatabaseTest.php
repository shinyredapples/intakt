<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use ArrayObject;
use Doctrine\DBAL\Connection as DbalConnection;
use Doctrine\DBAL\DriverManager;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

// Queued through the Doctrine transport and the serializer the instance uses (none is configured, so PhpSerializer), so the rows are the ones a consumer reads.
#[CoversClass(InstanceDatabase::class)]
final class InstanceDatabaseTest extends TestCase
{
    private DbalConnection $dbal;

    private PDO $pdo;

    public function testQueuedMessagesAreCountedByTheirClassInTheDefaultQueueOnly(): void
    {
        $this->send('default', new stdClass());
        $this->send('default', new stdClass());
        $this->send('default', new ArrayObject());
        $this->send('failed', new stdClass());

        self::assertSame(2, $this->database()->queued(stdClass::class));
    }

    public function testAMessageWithTheRedeliveryStampIsRetried(): void
    {
        $this->send('default', new stdClass(), new RedeliveryStamp(1));
        $this->send('default', new stdClass());

        $database = $this->database();

        self::assertSame([2, 1], [$database->queued(stdClass::class), $database->retried(stdClass::class)]);
    }

    public function testAMessageThatOnlyNamesTheClassAndTheStampInItsContentIsNeitherQueuedNorRetried(): void
    {
        $this->send('default', new ArrayObject([stdClass::class, RedeliveryStamp::class, 'X-Message-Stamp-'.RedeliveryStamp::class]));

        $database = $this->database();

        self::assertSame([0, 1, 0], [$database->queued(stdClass::class), $database->queued(ArrayObject::class), $database->retried(ArrayObject::class)]);
    }

    public function testAQueuedMessageThatCannotBeDecodedFailsTheCount(): void
    {
        $this->insert('not an envelope!', '[]');

        $this->expectException(RuntimeException::class);

        $this->database()->queued(stdClass::class);
    }

    public function testTheFailureOfAnUndecodableMessageDoesNotQuoteItsContent(): void
    {
        $this->insert('broken envelope private-fixture-value', '[]');

        try {
            $this->database()->queued(stdClass::class);
            self::fail('A body that cannot be decoded did not fail the count.');
        } catch (RuntimeException $failure) {
            self::assertStringNotContainsString('private-fixture-value', $failure->getMessage());
        }
    }

    public function testHeadersThatAreNotAJsonObjectFailTheCountWithoutQuotingThem(): void
    {
        $this->insert('{}', 'private-fixture-value');

        try {
            $this->database()->queued(stdClass::class);
            self::fail('Headers that cannot be decoded did not fail the count.');
        } catch (RuntimeException $failure) {
            self::assertStringNotContainsString('private-fixture-value', $failure->getMessage());
        }
    }

    // Rows inserted by hand, because the instance's PhpSerializer writes no headers, while a serializer that does puts the class in the type header and each stamp under its own header key.
    public function testAMessageIsCountedByItsTypeHeaderAndRetriedByItsRedeliveryStampHeader(): void
    {
        $this->insert('{}', json_encode(['type' => stdClass::class, 'X-Message-Stamp-'.RedeliveryStamp::class => '[{"retryCount":1}]'], JSON_THROW_ON_ERROR));
        $this->insert('{}', json_encode(['type' => stdClass::class], JSON_THROW_ON_ERROR));

        $database = $this->database();

        self::assertSame([2, 1], [$database->queued(stdClass::class), $database->retried(stdClass::class)]);
    }

    public function testAMessageWithATypeHeaderThatOnlyNamesTheClassAndTheStampElsewhereIsNeitherQueuedNorRetried(): void
    {
        $stampHeader = 'X-Message-Stamp-'.RedeliveryStamp::class;
        $this->insert(json_encode([stdClass::class, $stampHeader], JSON_THROW_ON_ERROR), json_encode(['type' => ArrayObject::class, 'note' => $stampHeader.' '.stdClass::class, $stampHeader.'-Not' => '[]'], JSON_THROW_ON_ERROR));
        $this->insert('{}', json_encode(['type' => stdClass::class.'Other', $stampHeader => '[]'], JSON_THROW_ON_ERROR));

        $database = $this->database();

        self::assertSame([0, 0, 1, 0], [$database->queued(stdClass::class), $database->retried(stdClass::class), $database->queued(ArrayObject::class), $database->retried(ArrayObject::class)]);
    }

    public function testFetchedMessagesOfEveryClassAreCountedInTheDefaultQueueOnly(): void
    {
        $this->send('default', new stdClass());
        $this->send('default', new ArrayObject());
        $this->send('default', new stdClass());
        $this->send('failed', new stdClass());
        $this->fetch('default');
        $this->fetch('default');
        $this->fetch('failed');

        self::assertSame(2, $this->database()->fetchedNotAcknowledged());
    }

    public function testWaitingMessagesOfEveryClassAreCountedInTheDefaultQueueOnly(): void
    {
        $this->send('default', new stdClass());
        $this->send('default', new ArrayObject());
        $this->send('failed', new stdClass());
        $this->fetch('default');

        self::assertSame(2, $this->database()->waiting());
    }

    public function testAFetchedMessageCanBeMadeAvailableAgain(): void
    {
        $this->send('default', new stdClass());
        $this->fetch('default');
        $database = $this->database();

        $database->makeFetchedMessagesAvailable();

        self::assertSame([0, 1], [$database->fetchedNotAcknowledged(), $database->queued(stdClass::class)]);
    }

    // Ids against the append order, because the newest event has the highest position, while its id (a UUID) sorts anywhere.
    public function testLedgerRowsAreCountedAndReadNewestFirstByPosition(): void
    {
        $this->pdo->exec('INSERT INTO ledger_event (position, id, kind, payload) VALUES (1, \'b\', \'reviewer_started\', \'{"reviewer":"a"}\'), (2, \'a\', \'reviewer_started\', \'{"reviewer":"b"}\'), (3, \'c\', \'judge_done\', \'{}\')');
        $database = $this->database();

        self::assertSame(2, $database->ledgerRows('reviewer_started'));
        self::assertSame([['reviewer' => 'b']], $database->payloads('reviewer_started', 1));
    }

    protected function setUp(): void
    {
        $this->dbal = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $native = $this->dbal->getNativeConnection();
        self::assertInstanceOf(PDO::class, $native);
        $this->pdo = $native;
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        new Connection(['queue_name' => 'default'], $this->dbal)->setup();
        $this->pdo->exec('CREATE TABLE ledger_event (position INTEGER PRIMARY KEY, id TEXT, kind TEXT, payload TEXT)');
    }

    private function send(string $queue, object $message, RedeliveryStamp ...$stamps): void
    {
        $this->transport($queue)->send(new Envelope($message, $stamps));
    }

    private function transport(string $queue): DoctrineTransport
    {
        return new DoctrineTransport(new Connection(['queue_name' => $queue, 'auto_setup' => false], $this->dbal), new PhpSerializer());
    }

    private function insert(string $body, string $headers): void
    {
        $this->pdo->prepare('INSERT INTO messenger_messages (body, headers, queue_name, created_at, available_at) VALUES (?, ?, \'default\', \'2026-11-01 00:00:00\', \'2026-11-01 00:00:00\')')->execute([$body, $headers]);
    }

    private function database(): InstanceDatabase
    {
        return new InstanceDatabase($this->pdo);
    }

    private function fetch(string $queue): void
    {
        self::assertNotSame([], [...$this->transport($queue)->get()]);
    }
}
