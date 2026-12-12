<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Platform\Infrastructure;

use Intakt\Core\Platform\Infrastructure\AsyncDeliveryLocks;
use Intakt\Core\Platform\Infrastructure\HeldDelivery;
use Intakt\Core\Platform\Infrastructure\TrackedAsyncReceiver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use UnexpectedValueException;

#[CoversClass(TrackedAsyncReceiver::class)]
#[UsesClass(AsyncDeliveryLocks::class)]
#[UsesClass(HeldDelivery::class)]
final class TrackedAsyncReceiverTest extends TestCase
{
    private string $directory;

    public function testATransportThatIsNotDoctrinesIsConsumedAsItIs(): void
    {
        $transport = new InMemoryTransport();

        self::assertSame($transport, TrackedAsyncReceiver::around($transport, $this->locks()));
    }

    public function testEachReceivedDeliveryReachesTheWorkerWithItsLockHeld(): void
    {
        $received = [...$this->receiverOf(['7', '8'])->get(2)];

        self::assertCount(2, array_filter(array_map(static fn (Envelope $each) => $each->last(HeldDelivery::class), $received)));
        self::assertNull($this->locks()->holdWhenNoConsumerIsAlive('7'));
        self::assertNull($this->locks()->holdWhenNoConsumerIsAlive('8'));
    }

    // The first delivery's lock is let go with the failure, because the worker never gets it and recovery must be able to give its row back.
    public function testADeliveryThatCannotBeLockedStopsTheReceiptInsteadOfReachingTheWorkerUnlocked(): void
    {
        $receiver = $this->receiverOf(['7', 'not-a-row-id']);

        try {
            $receiver->get(2);
            self::fail('A delivery without its lock was handed to the worker.');
        } catch (UnexpectedValueException) {
            self::assertSame([], $this->locks()->holdWhenNoConsumerIsAlive('7'));
        }
    }

    public function testAHeldDeliveryIsLeftOutWhenItsEnvelopeGoesBackToTheQueue(): void
    {
        $held = $this->locks()->hold('7');
        $serializer = new PhpSerializer();

        $again = $serializer->decode($serializer->encode(new Envelope(new stdClass(), [$held])));

        self::assertNull($again->last(HeldDelivery::class));
        $held->release();
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/intakt-tracked-receiver-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    // Doctrine's own receiver over a stubbed queue connection, so the rows it hands out are the ones the test names.
    /**
     * @param list<string> $ids
     */
    private function receiverOf(array $ids): ReceiverInterface
    {
        $serializer = new PhpSerializer();
        $encoded = $serializer->encode(new Envelope(new stdClass()));
        $connection = self::createStub(Connection::class);
        $connection->method('get')->willReturn(array_map(static fn (string $id): array => ['id' => $id, ...$encoded], $ids));

        return TrackedAsyncReceiver::around(new DoctrineTransport($connection, $serializer), $this->locks());
    }

    private function locks(): AsyncDeliveryLocks
    {
        return new AsyncDeliveryLocks($this->directory.'/deliveries', new MockClock());
    }
}
