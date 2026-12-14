<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Platform\UseCase\RecoverAsyncDeliveries;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Platform\Infrastructure\AsyncDeliveryLocks;
use Intakt\Core\Platform\Infrastructure\DeliveryLockFailed;
use Intakt\Core\Platform\Infrastructure\HeldDelivery;
use Intakt\Core\Platform\UseCase\RecoverAsyncDeliveries\AbandonedAsyncDeliveries;
use Intakt\Core\Platform\UseCase\RecoverAsyncDeliveries\AsyncQueue;
use Intakt\Core\Platform\UseCase\RecoverAsyncDeliveries\AsyncQueueNotRecoverable;
use Intakt\Core\Platform\UseCase\RecoverAsyncDeliveries\RecoverAsyncDeliveriesCommand;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use Intakt\Tests\Support\ConsoleDisplay;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Application;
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
#[CoversClass(AbandonedAsyncDeliveries::class)]
#[CoversClass(AsyncQueue::class)]
#[CoversClass(AsyncQueueNotRecoverable::class)]
#[UsesClass(AsyncDeliveryLocks::class)]
#[UsesClass(DeliveryLockFailed::class)]
#[UsesClass(HeldDelivery::class)]
final class RecoverAsyncDeliveriesCommandTest extends TestCase
{
    private string $folder;

    public function testTheCommandReportsTheDeliveriesItGaveBack(): void
    {
        $id = $this->deliveredAndLeftByAKilledConsumer();

        $tester = $this->whenTheCommandRuns($this->folder.'/locks');

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertThat($tester->getDisplay(), ConsoleDisplay::shows('Deliveries given back to the async queue: 1.'));
        self::assertNull($this->connection()->fetchOne('SELECT delivered_at FROM messenger_messages WHERE id = ?', [$id]));
    }

    public function testTheCommandFailsUnderAnUnsearchableParentAndLeavesTheQueueAlone(): void
    {
        $id = $this->deliveredAndLeftByAKilledConsumer();
        $deliveredAt = $this->deliveredAt($id);
        mkdir($this->folder.'/closed');
        chmod($this->folder.'/closed', 0o600);

        if (is_executable($this->folder.'/closed')) {
            self::markTestSkipped('This process bypasses directory permissions, so the parent stays searchable.');
        }

        $tester = $this->whenTheCommandRuns($this->folder.'/closed/locks');

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertThat($tester->getDisplay(), ConsoleDisplay::shows(sprintf('The delivery lock "%s" cannot be reached.', $this->folder.'/closed/locks')));
        self::assertSame($deliveredAt, $this->deliveredAt($id));
    }

    public function testTheCommandRefusesAQueueThatIsNotOnDoctrine(): void
    {
        $tester = $this->whenTheCommandRuns($this->folder.'/locks', 'in-memory://');

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertThat($tester->getDisplay(), ConsoleDisplay::shows('The async queue is not on a Doctrine transport, so it has no deliveries to recover.'));
    }

    public function testTheCommandRefusesAnExcludedMessageClassThatDoesNotExist(): void
    {
        $id = $this->deliveredAndLeftByAKilledConsumer();
        $deliveredAt = $this->deliveredAt($id);

        $tester = $this->whenTheCommandRuns($this->folder.'/locks', 'doctrine://default', 'Intakt\Core\Review\UseCase\RunReviewRound\RenamedReviewerMessage');

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertThat($tester->getDisplay(), ConsoleDisplay::shows('does not exist, so no delivery was given back.'));
        self::assertSame($deliveredAt, $this->deliveredAt($id));
    }

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/intakt-recover-async-deliveries-'.bin2hex(random_bytes(6));
        mkdir($this->folder);
        $this->queue()->setup();
    }

    protected function tearDown(): void
    {
        if (is_dir($this->folder.'/closed')) {
            chmod($this->folder.'/closed', 0o700);
        }

        new Filesystem()->remove($this->folder);
    }

    // Written by hand, because a free lock file and a marker dated in the second of the row's delivered_at are exactly what a tracked consumer killed after its fetch leaves.
    private function deliveredAndLeftByAKilledConsumer(): string
    {
        $transport = new DoctrineTransport($this->queue(), new PhpSerializer());
        $id = $transport->send(new Envelope(new stdClass()))->last(TransportMessageIdStamp::class)?->getId();
        self::assertIsNumeric($id);
        $id = (string) $id;
        $transport->get();
        mkdir($this->folder.'/locks');
        touch($this->folder.'/locks/'.$id.AsyncDeliveryLocks::LOCK);
        file_put_contents($this->folder.'/locks/'.$id.AsyncDeliveryLocks::MARKER, $this->deliveredAt($id));

        return $id;
    }

    private function whenTheCommandRuns(string $directory, string $dsn = 'doctrine://default', string $messageLeftToItsTimeout = ReviewWithReviewer::class): CommandTester
    {
        $doctrine = self::createStub(ManagerRegistry::class);
        $doctrine->method('getConnection')->willReturn($this->connection());
        $clock = new MockClock('2026-12-12 10:00:00');
        $application = new Application();
        $application->addCommand(new RecoverAsyncDeliveriesCommand(new AbandonedAsyncDeliveries(
            $doctrine,
            $dsn,
            new PhpSerializer(),
            new AsyncDeliveryLocks($directory, $clock, 5400, $clock),
            $messageLeftToItsTimeout,
        )));
        $tester = new CommandTester($application->find('intakt:messenger:recover-async-deliveries'));
        $tester->execute([]);

        return $tester;
    }

    private function deliveredAt(string $id): string
    {
        $deliveredAt = $this->connection()->fetchOne('SELECT delivered_at FROM messenger_messages WHERE id = ?', [$id]);
        self::assertIsString($deliveredAt);

        return $deliveredAt;
    }

    private function queue(): DoctrineQueue
    {
        return new DoctrineQueue(['redeliver_timeout' => 5400, 'auto_setup' => false], $this->connection());
    }

    private function connection(): Connection
    {
        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->folder.'/queue.db']);
    }
}
