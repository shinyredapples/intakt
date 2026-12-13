<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Platform\UseCase\RecoverAsyncDeliveries;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Intakt\Core\Platform\Infrastructure\AbandonedAsyncDeliveries;
use Intakt\Core\Platform\Infrastructure\AsyncDeliveryLocks;
use Intakt\Core\Platform\Infrastructure\DeliveryLockFailed;
use Intakt\Core\Platform\Infrastructure\HeldDelivery;
use Intakt\Core\Platform\UseCase\RecoverAsyncDeliveries\RecoverAsyncDeliveriesCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection as DoctrineQueue;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

#[Group('persistence')]
#[CoversClass(RecoverAsyncDeliveriesCommand::class)]
#[UsesClass(AbandonedAsyncDeliveries::class)]
#[UsesClass(AsyncDeliveryLocks::class)]
#[UsesClass(HeldDelivery::class)]
#[UsesClass(DeliveryLockFailed::class)]
final class RecoverAsyncDeliveriesCommandTest extends TestCase
{
    private string $folder;

    public function testTheCommandSaysHowManyMessagesItGaveBack(): void
    {
        $id = $this->deliveredWithAFreeLockFile();

        $tester = $this->tester($this->folder.'/locks');

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame("given back: 1\n", $tester->getDisplay());
        self::assertNull($this->connection()->fetchOne('SELECT delivered_at FROM messenger_messages WHERE id = ?', [$id]));
    }

    public function testTheCommandFailsWithTheReasonWhenTheLockDirectoryCannotBeReached(): void
    {
        $id = $this->deliveredWithAFreeLockFile();
        file_put_contents($this->folder.'/not-a-directory', '');

        $tester = $this->tester($this->folder.'/not-a-directory/locks');

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('cannot be reached', $tester->getDisplay());
        self::assertNotNull($this->connection()->fetchOne('SELECT delivered_at FROM messenger_messages WHERE id = ?', [$id]));
    }

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/intakt-recover-command-'.bin2hex(random_bytes(6));
        mkdir($this->folder.'/locks', 0o700, true);
        $this->queue()->setup();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
    }

    // Touched a minute after Doctrine's delivery, because a consumer always touches its file after delivered_at is written; the recovery's clock stands at that minute too, since a file from its future proves nothing.
    private function deliveredWithAFreeLockFile(): string
    {
        $transport = new DoctrineTransport($this->queue(), new PhpSerializer());
        $id = $transport->send(new Envelope(new stdClass()))->last(TransportMessageIdStamp::class)?->getId();
        self::assertIsNumeric($id);
        $transport->get();
        touch(sprintf('%s/locks/%s-%s.lock', $this->folder, $id, bin2hex(random_bytes(8))), new MockClock('+1 minute')->now()->getTimestamp());

        return (string) $id;
    }

    private function tester(string $lockDirectory): CommandTester
    {
        $deliveries = new AbandonedAsyncDeliveries($this->connection(), new PhpSerializer(), new AsyncDeliveryLocks($lockDirectory, new MockClock('+1 minute')), []);
        $tester = new CommandTester(new Command(null, new RecoverAsyncDeliveriesCommand($deliveries)));
        $tester->execute([]);

        return $tester;
    }

    private function connection(): Connection
    {
        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->folder.'/queue.db']);
    }

    private function queue(): DoctrineQueue
    {
        return new DoctrineQueue(['redeliver_timeout' => 5400, 'auto_setup' => false], $this->connection());
    }
}
