<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Platform\Infrastructure\AsyncQueuedMessages;
use Intakt\Core\Review\UseCase\DecideRound\DecideRound;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerMessagesInQueue;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

// On the application's Doctrine transports, which the test environment otherwise replaces with in-memory ones, because the rows a worker cannot take yet are the ones the transport's own listing leaves out.
#[Group('persistence')]
#[CoversClass(ReviewerMessagesInQueue::class)]
#[UsesClass(AsyncQueuedMessages::class)]
#[UsesClass(ReviewWithReviewer::class)]
#[UsesClass(DecideRound::class)]
final class ReviewerMessagesInQueueTest extends KernelTestCase
{
    private const string TRANSPORT_DSN = 'MESSENGER_TRANSPORT_DSN';
    private const string REVIEWER = '0192a000-0000-7000-8000-000000000001';

    private ?string $configuredDsn;
    private DoctrineTransport $async;
    private DoctrineTransport $failed;

    public function testAMessageAWorkerCanTakeNowIsInTheQueue(): void
    {
        $this->async->send(new Envelope(new ReviewWithReviewer(self::REVIEWER)));

        self::assertTrue($this->messages()->holdsOneFor(self::REVIEWER));
    }

    public function testAMessageTheStartGateDelayedIsInTheQueue(): void
    {
        $this->async->send(new Envelope(new ReviewWithReviewer(self::REVIEWER), [new DelayStamp(60_000)]));

        self::assertTrue($this->messages()->holdsOneFor(self::REVIEWER));
    }

    public function testAMessageAWorkerTookAndHasNotSettledIsInTheQueue(): void
    {
        $this->async->send(new Envelope(new ReviewWithReviewer(self::REVIEWER)));
        self::assertCount(1, [...$this->async->get()]);

        self::assertTrue($this->messages()->holdsOneFor(self::REVIEWER));
    }

    public function testAMessageAWorkerSettledIsGone(): void
    {
        $this->async->send(new Envelope(new ReviewWithReviewer(self::REVIEWER)));
        foreach ($this->async->get() as $taken) {
            $this->async->ack($taken);
        }

        self::assertFalse($this->messages()->holdsOneFor(self::REVIEWER));
    }

    public function testAMessageOfAnotherReviewerIsNoMessageOfThisOne(): void
    {
        $this->async->send(new Envelope(new ReviewWithReviewer('0192a000-0000-7000-8000-000000000002')));

        self::assertFalse($this->messages()->holdsOneFor(self::REVIEWER));
    }

    public function testAnotherMessageThatHoldsTheSameIdIsNoMessageOfTheReviewer(): void
    {
        $this->async->send(new Envelope(new DecideRound(self::REVIEWER)));

        self::assertFalse($this->messages()->holdsOneFor(self::REVIEWER));
    }

    public function testAJudgingARetryDelayedIsInTheQueueAndOneAWorkerSettledIsGone(): void
    {
        $this->async->send(new Envelope(new DecideRound(self::REVIEWER), [new DelayStamp(60_000)]));
        $delayed = $this->messages()->holdsJudgingOf(self::REVIEWER);
        $this->async->send(new Envelope(new DecideRound('0192a000-0000-7000-8000-000000000003')));
        foreach ($this->async->get() as $taken) {
            $this->async->ack($taken);
        }

        self::assertSame([true, false, false], [$delayed, $this->messages()->holdsJudgingOf('0192a000-0000-7000-8000-000000000003'), $this->messages()->holdsOneFor(self::REVIEWER)]);
    }

    public function testAMessageParkedInTheFailureTransportIsGone(): void
    {
        $this->failed->send(new Envelope(new ReviewWithReviewer(self::REVIEWER)));

        self::assertFalse($this->messages()->holdsOneFor(self::REVIEWER));
    }

    public function testARowThatMentionsTheReviewerButDoesNotDecodeCountsAsItsMessage(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $connection->executeStatement("INSERT INTO messenger_messages (body, headers, queue_name, created_at, available_at) VALUES ('garbage ".self::REVIEWER."', '{\"type\":\"Gone\\\\Klass\"}', 'default', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");

        self::assertTrue($this->messages()->holdsOneFor(self::REVIEWER));
    }

    public function testOnAnInMemoryQueueAMessageNotYetSettledIsInTheQueueAndASettledOneIsGone(): void
    {
        $queue = new InMemoryTransport();
        $queue->send(new Envelope(new ReviewWithReviewer(self::REVIEWER)));
        $messages = $this->messagesOn('in-memory://', $queue);
        $before = $messages->holdsOneFor(self::REVIEWER);
        foreach ($queue->get() as $taken) {
            $queue->ack($taken);
        }

        self::assertSame([true, false], [$before, $messages->holdsOneFor(self::REVIEWER)]);
    }

    protected function setUp(): void
    {
        $configured = $_ENV[self::TRANSPORT_DSN] ?? null;
        $this->configuredDsn = is_string($configured) ? $configured : null;
        $_ENV[self::TRANSPORT_DSN] = 'doctrine://default';

        $container = self::getContainer();
        EmptyDatabase::in($container);
        $async = $container->get('messenger.transport.async');
        $failed = $container->get('messenger.transport.failed');
        assert($async instanceof DoctrineTransport && $failed instanceof DoctrineTransport);
        $this->async = $async;
        $this->failed = $failed;
        $this->async->setup();
    }

    protected function tearDown(): void
    {
        if (null === $this->configuredDsn) {
            unset($_ENV[self::TRANSPORT_DSN]);
        } else {
            $_ENV[self::TRANSPORT_DSN] = $this->configuredDsn;
        }

        parent::tearDown();
    }

    private function messages(): ReviewerMessagesInQueue
    {
        return $this->messagesOn('doctrine://default', $this->async);
    }

    private function messagesOn(string $dsn, DoctrineTransport|InMemoryTransport $queue): ReviewerMessagesInQueue
    {
        return new ReviewerMessagesInQueue(new AsyncQueuedMessages(self::getContainer()->get('doctrine'), $dsn, new PhpSerializer(), $queue));
    }
}
