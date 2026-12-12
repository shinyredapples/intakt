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
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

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

    public function testAHeldDeliveryIsLeftOutWhenItsEnvelopeGoesBackToTheQueue(): void
    {
        $held = $this->locks()->hold('7');
        self::assertInstanceOf(HeldDelivery::class, $held);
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

    private function locks(): AsyncDeliveryLocks
    {
        return new AsyncDeliveryLocks(new LockFactory(new FlockStore($this->directory)), $this->directory.'/deliveries');
    }
}
