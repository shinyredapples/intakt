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
        $this->pdo->exec('INSERT INTO messenger_messages (body, headers, queue_name, created_at, available_at) VALUES (\'not an envelope!\', \'[]\', \'default\', \'2026-11-01 00:00:00\', \'2026-11-01 00:00:00\')');

        $this->expectException(RuntimeException::class);

        $this->database()->queued(stdClass::class);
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

    private function database(): InstanceDatabase
    {
        return new InstanceDatabase($this->pdo);
    }

    private function fetch(string $queue): void
    {
        self::assertNotSame([], [...$this->transport($queue)->get()]);
    }
}
