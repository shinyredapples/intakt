<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Platform;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Intakt\Core\Dashboard\UseCase\PublishWaitingPage\PublishWaitingPage;
use Intakt\Core\Platform\Contract\PlatformServices;
use Intakt\Core\Platform\Infrastructure\AbandonedAsyncDeliveries;
use Intakt\Core\Platform\Infrastructure\AsyncDeliveryLocks;
use Intakt\Core\Platform\Infrastructure\AsyncQueue;
use Intakt\Core\Platform\Infrastructure\HeldDelivery;
use Intakt\Core\Platform\Infrastructure\TrackAsyncReceiverPass;
use Intakt\Core\Platform\Infrastructure\TrackedAsyncReceiver;
use Intakt\Core\Platform\UseCase\RecoverAsyncDeliveries\RecoverAsyncDeliveriesCommand;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\SecondProcess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransportFactory;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

// On the application's Doctrine transport and its queue table, with each consumer in a process of its own, because only a process that ends releases its file locks the way a killed consumer does.
#[Group('persistence')]
#[CoversClass(AbandonedAsyncDeliveries::class)]
#[CoversClass(TrackedAsyncReceiver::class)]
#[CoversClass(TrackAsyncReceiverPass::class)]
#[CoversClass(RecoverAsyncDeliveriesCommand::class)]
#[UsesClass(AsyncDeliveryLocks::class)]
#[UsesClass(AsyncQueue::class)]
#[UsesClass(HeldDelivery::class)]
final class AsyncDeliveryRecoveryOnSqliteTest extends KernelTestCase
{
    private const string TRANSPORT_DSN = 'MESSENGER_TRANSPORT_DSN';

    private const string RECEIVED = 'received';

    private const string FINISH = 'finish';

    private const string NEVER = 'never';

    private const string DECODE = 'decode';

    private const string WAITING_FOR_THE_CLAIM = 'waiting for the claim';

    private string $configuredDsn;

    private DoctrineTransport $queue;

    private Connection $database;

    /** @var list<SecondProcess> */
    private array $consumers = [];

    public function testRecoveryGivesBackTheMessageOfAKilledConsumerBeforeItsTimeout(): void
    {
        $sent = $this->sent(new Envelope(new PublishWaitingPage()));
        $this->killedAfterReceiving(1);

        $given = $this->recover();
        $again = $this->queue->get();

        self::assertStringContainsString('1 abandoned deliveries given back', $given);
        self::assertSame([$sent], array_map($this->idOf(...), [...$again]));
    }

    public function testRecoveryLeavesALiveDeliveryAloneAlsoWhenItRunsAgain(): void
    {
        $sent = $this->sent(new Envelope(new PublishWaitingPage()));
        $consumer = $this->liveAfterReceiving();
        $delivered = $this->deliveredAt($sent);

        $first = $this->recover();
        $second = $this->recover();

        self::assertStringContainsString('0 abandoned deliveries given back', $first);
        self::assertStringContainsString('0 abandoned deliveries given back', $second);
        self::assertSame($delivered, $this->deliveredAt($sent));
        self::assertSame([], [...$this->queue->get()]);
        $consumer->mark(self::FINISH);
        self::assertSame('acknowledged', $consumer->outcome());
    }

    // Separate instances on one directory, because two containers on one volume share only the database and that directory; the outgoing envelope is dropped, because that frees its lock the way that consumer's end does.
    public function testASecondContainerOnTheSameLockDirectoryLeavesALiveDeliveryAloneUntilItsConsumerEnds(): void
    {
        $sent = $this->sent(new Envelope(new PublishWaitingPage()));
        $outgoing = TrackedAsyncReceiver::around($this->queue, new AsyncDeliveryLocks($this->lockDirectory(), new NativeClock()));
        $held = [...$outgoing->get()];
        $delivered = $this->deliveredAt($sent);
        $incoming = new AbandonedAsyncDeliveries(self::getContainer()->get('doctrine'), new AsyncDeliveryLocks($this->lockDirectory(), new NativeClock()), new PhpSerializer(), 'doctrine://default', ['auto_setup' => false], []);

        $whileItRuns = [$incoming->giveBack(), $incoming->giveBack()];
        $unchanged = $this->deliveredAt($sent);
        unset($held);
        $afterItEnded = $incoming->giveBack();

        self::assertSame([0, 0], $whileItRuns);
        self::assertSame($delivered, $unchanged);
        self::assertSame(1, $afterItEnded);
        self::assertSame([$sent], array_map($this->idOf(...), [...$this->queue->get()]));
    }

    // Taken through the raw Doctrine transport, as a consumer of a release without delivery locks takes it, because an outgoing container of that release may still work on it during the first upgrade.
    public function testRecoveryLeavesADeliveryOfAConsumerWithoutDeliveryLocksAlone(): void
    {
        $sent = $this->sent(new Envelope(new PublishWaitingPage()));
        $untracked = [...$this->queue->get()];
        $delivered = $this->deliveredAt($sent);

        $first = $this->recover();
        $second = $this->recover();

        self::assertSame([$sent], array_map($this->idOf(...), $untracked));
        self::assertIsString($delivered);
        self::assertStringContainsString('0 abandoned deliveries given back', $first);
        self::assertStringContainsString('0 abandoned deliveries given back', $second);
        self::assertSame($delivered, $this->deliveredAt($sent));
        self::assertSame([], [...$this->queue->get()]);
    }

    // The killed consumer's file is set back with the row, because Doctrine hands a row out again only after redeliver_timeout, so in a real install that file is at least that old when a consumer without delivery locks takes the row again.
    public function testRecoveryLeavesARowTakenAgainByAConsumerWithoutDeliveryLocksAloneDespiteAStaleFreeFile(): void
    {
        $sent = $this->sent(new Envelope(new PublishWaitingPage()));
        $this->killedAfterReceiving(1);
        $this->database->executeStatement("UPDATE messenger_messages SET delivered_at = '2000-01-01 00:00:00' WHERE id = ?", [$sent]);
        $stale = $this->lockFilesOf($sent);
        array_map(static fn (string $file): bool => touch($file, 946_684_800), $stale);
        $untracked = [...$this->queue->get()];
        $delivered = $this->deliveredAt($sent);

        $given = $this->recover();

        self::assertCount(1, $stale);
        self::assertSame([$sent], array_map($this->idOf(...), $untracked));
        self::assertNotSame('2000-01-01 00:00:00', $delivered);
        self::assertStringContainsString('0 abandoned deliveries given back', $given);
        self::assertSame($delivered, $this->deliveredAt($sent));
    }

    // The file is set back first, so only the keepalive's touch can make it as new as the delivered_at the keepalive wrote; the envelope is dropped, because that frees its lock the way the consumer's death does.
    public function testRecoveryGivesBackADeliveryKeptAliveByAConsumerThatWasThenKilled(): void
    {
        $sent = $this->sent(new Envelope(new PublishWaitingPage()));
        $receiver = TrackedAsyncReceiver::around($this->queue, $this->locks());
        assert($receiver instanceof TrackedAsyncReceiver);
        $held = [...$receiver->get()];
        $this->database->executeStatement("UPDATE messenger_messages SET delivered_at = '2000-01-01 00:00:00' WHERE id = ?", [$sent]);
        array_map(static fn (string $file): bool => touch($file, 946_684_800), $this->lockFilesOf($sent));
        array_map(static fn (Envelope $envelope) => $receiver->keepalive($envelope), $held);
        $keptAlive = $this->deliveredAt($sent);
        unset($held);

        $given = $this->recover();

        self::assertNotSame('2000-01-01 00:00:00', $keptAlive);
        self::assertStringContainsString('1 abandoned deliveries given back', $given);
        self::assertSame([$sent], array_map($this->idOf(...), [...$this->queue->get()]));
    }

    public function testAnAcknowledgedDeliveryLeavesNoLockFileBehind(): void
    {
        $this->sent(new Envelope(new PublishWaitingPage()));
        $consumer = $this->liveAfterReceiving();

        $consumer->mark(self::FINISH);
        $consumer->outcome();

        // Only the claim's own file is left, because Symfony's FlockStore keeps it for the next claim.
        self::assertSame([], glob($this->lockDirectory().'/[0-9]*'));
        self::assertCount(1, (array) glob($this->lockDirectory().'/sf.*'));
        self::assertSame(0, $this->queue->getMessageCount());
    }

    public function testRecoveryLeavesAReviewerDeliveryAndTheReviewersHoldsAlone(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $this->emptyQueue();
        $fixture->startOn($this->commandBus(), 1);
        $this->database->executeStatement("UPDATE round_reviewer SET started_at = '2026-12-12 10:00:00'");
        $holds = $this->database->fetchAllAssociative('SELECT * FROM round_reviewer ORDER BY id');
        $this->killedAfterReceiving(2);
        $reviewer = $this->deliveredRowsOf(ReviewWithReviewer::class);

        $first = $this->recover();
        $second = $this->recover();

        self::assertStringContainsString('1 abandoned deliveries given back', $first);
        self::assertStringContainsString('0 abandoned deliveries given back', $second);
        self::assertCount(1, $reviewer);
        self::assertSame($reviewer, $this->deliveredRowsOf(ReviewWithReviewer::class));
        self::assertSame($holds, $this->database->fetchAllAssociative('SELECT * FROM round_reviewer ORDER BY id'));
    }

    public function testRecoveryLeavesDelayedAndFailedMessagesAlone(): void
    {
        $this->sent(new Envelope(new PublishWaitingPage(), [new DelayStamp(60_000)]));
        $this->failedTransport()->send(new Envelope(new PublishWaitingPage()));
        $rows = $this->database->fetchAllAssociative('SELECT * FROM messenger_messages ORDER BY id');
        $consumer = SecondProcess::forked(function (SecondProcess $self): string {
            $this->database->close();
            $received = count([...$this->failedTransport()->get()]);
            $self->mark(self::RECEIVED);
            $self->waitFor(self::NEVER);

            return (string) $received;
        });
        $this->consumers[] = $consumer;
        $consumer->waitFor(self::RECEIVED);
        $consumer->abandon();
        $afterTheFailedOne = $this->database->fetchAllAssociative('SELECT * FROM messenger_messages ORDER BY id');

        $given = $this->recover();

        self::assertNotSame($rows, $afterTheFailedOne, 'the failed message was never delivered');
        self::assertStringContainsString('0 abandoned deliveries given back', $given);
        self::assertSame($afterTheFailedOne, $this->database->fetchAllAssociative('SELECT * FROM messenger_messages ORDER BY id'));
    }

    // The first consumer's envelope is dropped because that frees its lock the way its death does, while the second consumer that Doctrine handed the same row to after redeliver_timeout still works on it.
    public function testRecoveryLeavesADeliveryHandedOutAgainAloneWhenItsFirstConsumerIsGone(): void
    {
        $sent = $this->sent(new Envelope(new PublishWaitingPage()));
        $receiver = $this->receiver();
        $first = [...$receiver->get()];
        $this->database->executeStatement("UPDATE messenger_messages SET delivered_at = '2000-01-01 00:00:00' WHERE id = ?", [$sent]);
        $second = [...$receiver->get()];
        unset($first);
        $delivered = $this->deliveredAt($sent);

        $given = $this->recover();

        self::assertCount(1, $second);
        self::assertStringContainsString('0 abandoned deliveries given back', $given);
        self::assertSame($delivered, $this->deliveredAt($sent));
    }

    public function testRecoveryLeavesAnUndecodableDeliveryAlone(): void
    {
        $this->database->insert('messenger_messages', [
            'body' => 'broken',
            'headers' => '{}',
            'queue_name' => 'default',
            'created_at' => '2000-01-01 00:00:00',
            'available_at' => '2000-01-01 00:00:00',
            'delivered_at' => '2000-01-01 00:00:00',
        ]);

        $given = $this->recover();

        self::assertStringContainsString('0 abandoned deliveries given back', $given);
        self::assertSame('2000-01-01 00:00:00', $this->database->fetchOne('SELECT delivered_at FROM messenger_messages'));
    }

    // The consumer stops inside TrackedAsyncReceiver::get(), in its serializer's decode, which Doctrine calls after it marked the row delivered and before the receiver takes the delivery lock; in that order recovery without the claim saw a live delivery as abandoned. Recovery's clock marks each wait for the claim, so the test goes on only once recovery found the claim taken.
    public function testRecoveryWaitsForAConsumerBetweenItsReceiptAndItsDeliveryLock(): void
    {
        $sent = $this->sent(new Envelope(new PublishWaitingPage()));
        $consumer = SecondProcess::forked(function (SecondProcess $self): string {
            $this->database->close();
            $receiver = TrackedAsyncReceiver::around($this->queueDecodingWith($this->pausingSerializer($self)), $this->locks());
            $received = [...$receiver->get()];
            $self->waitFor(self::FINISH);
            array_map($receiver->ack(...), $received);

            return 1 === count($received) ? 'acknowledged' : 'received '.count($received);
        });
        $this->consumers[] = $consumer;
        $consumer->waitFor(self::RECEIVED);
        $delivered = $this->deliveredAt($sent);
        $recovery = SecondProcess::forked(function (SecondProcess $self): string {
            $this->database->close();
            $locks = new AsyncDeliveryLocks($this->lockDirectory(), $this->clockMarkingEachWait($self));

            return (string) new AbandonedAsyncDeliveries(self::getContainer()->get('doctrine'), $locks, new PhpSerializer(), 'doctrine://default', ['auto_setup' => false], [])->giveBack();
        });
        $this->consumers[] = $recovery;
        $recovery->waitFor(self::WAITING_FOR_THE_CLAIM);

        $consumer->mark(self::DECODE);
        $given = $recovery->outcome();

        self::assertSame('0', $given);
        self::assertSame($delivered, $this->deliveredAt($sent));
        $consumer->mark(self::FINISH);
        self::assertSame('acknowledged', $consumer->outcome());
    }

    protected function setUp(): void
    {
        $configured = $_ENV[self::TRANSPORT_DSN] ?? '';
        $this->configuredDsn = is_string($configured) ? $configured : '';
        $_ENV[self::TRANSPORT_DSN] = 'doctrine://default';

        $container = self::getContainer();
        $queue = $container->get('messenger.transport.async');
        assert($queue instanceof DoctrineTransport);
        $this->queue = $queue;
        $this->database = $container->get('doctrine.dbal.default_connection');

        if (!$this->database->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('Only on SQLite, because a forked consumer shares the parent\'s socket to a database server and closing it ends the parent\'s session too.');
        }

        $this->emptyQueue();
        new Filesystem()->remove($this->lockDirectory());
    }

    protected function tearDown(): void
    {
        array_map(static fn (SecondProcess $consumer) => $consumer->abandon(), $this->consumers);
        new Filesystem()->remove($this->lockDirectory());
        $_ENV[self::TRANSPORT_DSN] = $this->configuredDsn;

        parent::tearDown();
    }

    private function emptyQueue(): void
    {
        $this->queue->setup();
        $this->database->executeStatement('DELETE FROM messenger_messages');
    }

    private function sent(Envelope $envelope): string
    {
        return $this->idOf($this->queue->send($envelope));
    }

    // Through the receiver messenger:consume async reads from, because that is the one whose locks recovery reads; the process then dies without acknowledging anything, as a killed consumer does.
    private function killedAfterReceiving(int $messages): void
    {
        $consumer = SecondProcess::forked(function (SecondProcess $self) use ($messages): string {
            $this->database->close();
            $receiver = $this->receiver();
            $received = [];

            for ($i = 0; $i < $messages; ++$i) {
                $received = [...$received, ...$receiver->get()];
            }

            $self->mark(self::RECEIVED);
            $self->waitFor(self::NEVER);

            return (string) count($received);
        });
        $this->consumers[] = $consumer;
        $consumer->waitFor(self::RECEIVED);
        $consumer->abandon();
    }

    // Taken from the lookup messenger:consume reads, so the test proves the compiler pass put the tracked receiver there; iterated, because the container rules see a name passed to get() as a service id.
    private function receiver(): ReceiverInterface
    {
        $receiver = iterator_to_array(self::getContainer()->get('messenger.receiver_locator'))['async'] ?? null;
        assert($receiver instanceof ReceiverInterface);

        return $receiver;
    }

    private function recover(): string
    {
        $tester = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('intakt:messenger:recover'));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();

        return $tester->getDisplay();
    }

    private function idOf(Envelope $envelope): string
    {
        $id = $envelope->last(TransportMessageIdStamp::class)?->getId();

        return is_int($id) || is_string($id) ? (string) $id : '';
    }

    private function liveAfterReceiving(): SecondProcess
    {
        $consumer = SecondProcess::forked(function (SecondProcess $self): string {
            $this->database->close();
            $receiver = $this->receiver();
            $received = [...$receiver->get()];
            $self->mark(self::RECEIVED);
            $self->waitFor(self::FINISH);
            array_map($receiver->ack(...), $received);

            return 1 === count($received) ? 'acknowledged' : 'received '.count($received);
        });
        $this->consumers[] = $consumer;
        $consumer->waitFor(self::RECEIVED);

        return $consumer;
    }

    private function deliveredAt(string $id): mixed
    {
        return $this->database->fetchOne('SELECT delivered_at FROM messenger_messages WHERE id = ?', [$id]);
    }

    private function commandBus(): MessageBusInterface
    {
        return self::getContainer()->get('command.bus');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function deliveredRowsOf(string $class): array
    {
        $rows = $this->database->fetchAllAssociative('SELECT * FROM messenger_messages WHERE delivered_at IS NOT NULL ORDER BY id');

        // The body is the serialized envelope with its slashes escaped, so the class name appears escaped the same way.
        return array_values(array_filter($rows, static fn (array $row): bool => is_string($row['body']) && str_contains($row['body'], addslashes($class))));
    }

    private function failedTransport(): DoctrineTransport
    {
        $failed = self::getContainer()->get('messenger.transport.failed');
        assert($failed instanceof DoctrineTransport);

        return $failed;
    }

    private function pausingSerializer(SecondProcess $self): SerializerInterface
    {
        return new readonly class($self, new PhpSerializer(), self::RECEIVED, self::DECODE) implements SerializerInterface {
            public function __construct(private SecondProcess $self, private SerializerInterface $serializer, private string $received, private string $decode)
            {
            }

            public function decode(array $encodedEnvelope): Envelope
            {
                $this->self->mark($this->received);
                $this->self->waitFor($this->decode);

                return $this->serializer->decode($encodedEnvelope);
            }

            public function encode(Envelope $envelope): array
            {
                return $this->serializer->encode($envelope);
            }
        };
    }

    private function queueDecodingWith(SerializerInterface $serializer): DoctrineTransport
    {
        return new DoctrineTransportFactory(self::getContainer()->get('doctrine'))->createTransport('doctrine://default', ['auto_setup' => false], $serializer);
    }

    private function locks(): AsyncDeliveryLocks
    {
        return self::getContainer()->get(AsyncDeliveryLocks::class);
    }

    /**
     * @return list<string>
     */
    private function lockFilesOf(string $id): array
    {
        return array_values(array_filter((array) glob($this->lockDirectory().'/'.$id.'-*.lock'), is_string(...)));
    }

    private function lockDirectory(): string
    {
        return self::getContainer()->getParameter(PlatformServices::ASYNC_DELIVERY_LOCKS);
    }

    // Sleeps only when the claim was taken, so its mark proves recovery tried to take it.
    private function clockMarkingEachWait(SecondProcess $self): ClockInterface
    {
        return new readonly class($self, new NativeClock(), self::WAITING_FOR_THE_CLAIM) implements ClockInterface {
            public function __construct(private SecondProcess $self, private NativeClock $clock, private string $waiting)
            {
            }

            public function now(): DateTimeImmutable
            {
                return $this->clock->now();
            }

            public function sleep(float|int $seconds): void
            {
                $this->self->mark($this->waiting);
                $this->clock->sleep($seconds);
            }

            public function withTimeZone(DateTimeZone|string $timezone): static
            {
                return $this;
            }
        };
    }
}
