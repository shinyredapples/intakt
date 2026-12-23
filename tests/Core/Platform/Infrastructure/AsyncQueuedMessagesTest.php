<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Platform\Infrastructure;

use Intakt\Core\Platform\Contract\QueuedMessages;
use Intakt\Core\Platform\Infrastructure\AsyncQueuedMessages;
use Intakt\Core\Review\UseCase\DecideRound\DecideRound;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Platform\DoctrineAsyncQueue;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;

// No waiting, delayed, taken, settled or parked row here, because the tests of the recoveries that read them cover those (ReviewerMessagesInQueueTest, ReleaseStrandedClaimsHandlerTest).
#[Group('persistence')]
#[CoversClass(AsyncQueuedMessages::class)]
#[UsesClass(DecideRound::class)]
final class AsyncQueuedMessagesTest extends KernelTestCase
{
    use DoctrineAsyncQueue;

    public function testAMentioningMessageTheCallerDoesNotNameIsNotHeld(): void
    {
        $this->async()->send(new Envelope(new DecideRound('round-7')));

        self::assertSame([true, false], [$this->holds('round-7'), $this->queuedMessages()->holdOneMentioning('round-7', static fn (): bool => false)]);
    }

    public function testARowThatDoesNotDecodeCountsOnlyForTheTextItMentions(): void
    {
        self::getContainer()->get('doctrine.dbal.default_connection')->executeStatement("INSERT INTO messenger_messages (body, headers, queue_name, created_at, available_at) VALUES ('garbage round-7', '[]', 'default', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");

        self::assertSame([true, false], [$this->holds('round-7'), $this->holds('round-8')]);
    }

    // Messenger stores such a body as base64, where the text cannot be searched in the database.
    public function testARetryWhoseFailureTextIsNotUtf8IsFoundByTheTextItMentions(): void
    {
        $this->async()->send(new Envelope(new DecideRound('round-7'), [new ErrorDetailsStamp('RuntimeException', 0, "fatal: \xFF")]));
        $body = self::getContainer()->get('doctrine.dbal.default_connection')->fetchOne('SELECT body FROM messenger_messages');

        self::assertIsString($body);
        self::assertStringNotContainsString('round-7', $body);
        self::assertSame([true, false], [$this->holds('round-7'), $this->holds('round-8')]);
    }

    public function testTheContainerReadsTheQueueThroughIt(): void
    {
        self::assertInstanceOf(AsyncQueuedMessages::class, self::getContainer()->get(QueuedMessages::class));
    }

    protected function setUp(): void
    {
        $this->useTheDoctrineQueue();
        EmptyDatabase::in(self::getContainer());
        $this->async()->setup();
    }

    protected function tearDown(): void
    {
        $this->restoreTheConfiguredQueue();
        parent::tearDown();
    }

    private function holds(string $round): bool
    {
        return $this->queuedMessages()->holdOneMentioning($round, static fn (object $message): bool => $message instanceof DecideRound && $round === $message->roundId);
    }
}
