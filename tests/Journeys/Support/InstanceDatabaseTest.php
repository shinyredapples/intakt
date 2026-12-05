<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use UnexpectedValueException;

#[CoversClass(InstanceDatabase::class)]
final class InstanceDatabaseTest extends TestCase
{
    private const string WANTED = ScriptedCall::class;

    private Connection $connection;

    public function testAMessageWhoseHeadersTypeIsExactlyTheClassCountsAsQueued(): void
    {
        $this->insert('body', ['type' => self::WANTED]);

        self::assertSame(1, new InstanceDatabase($this->connection)->queued(self::WANTED));
    }

    public function testAMessageWhoseBodyOnlyMentionsTheClassNameIsNotQueued(): void
    {
        $this->insert(self::WANTED, ['type' => 'Other\Message']);

        self::assertSame(0, new InstanceDatabase($this->connection)->queued(self::WANTED));
    }

    public function testATypeThatOnlyContainsTheClassNameIsNotQueued(): void
    {
        $this->insert('body', ['type' => self::WANTED.'Later']);
        $this->insert('body', ['type' => 'Prefix\\'.self::WANTED]);

        self::assertSame(0, new InstanceDatabase($this->connection)->queued(self::WANTED));
    }

    public function testAMessageWithARedeliveryStampHeaderKeyCountsAsRetried(): void
    {
        $this->insert('body', ['type' => self::WANTED, 'X-Message-Stamp-'.RedeliveryStamp::class => '[]']);
        $this->insert('body', ['type' => self::WANTED]);

        self::assertSame(1, new InstanceDatabase($this->connection)->retried(self::WANTED));
    }

    public function testAMessageThatMentionsTheStampOnlyInItsBodyOrAHeaderValueIsNotRetried(): void
    {
        $this->insert(RedeliveryStamp::class, ['type' => self::WANTED]);
        $this->insert('body', ['type' => self::WANTED, 'X-Other' => RedeliveryStamp::class]);

        self::assertSame(0, new InstanceDatabase($this->connection)->retried(self::WANTED));
    }

    public function testARetriedMessageOfAnotherClassIsNotCounted(): void
    {
        $this->insert('body', ['type' => 'Other\Message', 'X-Message-Stamp-'.RedeliveryStamp::class => '[]']);

        self::assertSame(0, new InstanceDatabase($this->connection)->retried(self::WANTED));
    }

    public function testHeadersThatAreNotJsonFailInsteadOfCountingAsNothing(): void
    {
        $this->connection->executeStatement("INSERT INTO messenger_messages (body, headers) VALUES ('body', 'not json')");

        $this->expectException(UnexpectedValueException::class);

        new InstanceDatabase($this->connection)->queued(self::WANTED);
    }

    public function testHeadersThatAreNotAnObjectFail(): void
    {
        $this->connection->executeStatement("INSERT INTO messenger_messages (body, headers) VALUES ('body', '\"text\"')");

        $this->expectException(UnexpectedValueException::class);

        new InstanceDatabase($this->connection)->retried(self::WANTED);
    }

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('CREATE TABLE messenger_messages (id INTEGER PRIMARY KEY AUTOINCREMENT, body TEXT NOT NULL, headers TEXT NOT NULL)');
    }

    /**
     * @param array<string, string> $headers
     */
    private function insert(string $body, array $headers): void
    {
        $this->connection->executeStatement('INSERT INTO messenger_messages (body, headers) VALUES (?, ?)', [$body, json_encode($headers, JSON_THROW_ON_ERROR)]);
    }
}
