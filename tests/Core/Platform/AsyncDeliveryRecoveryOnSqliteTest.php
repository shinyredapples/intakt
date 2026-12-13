<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Platform;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Intakt\Core\Platform\Infrastructure\AsyncDeliveryLocks;
use Intakt\Core\Platform\Infrastructure\DeliveryLockFailed;
use Intakt\Core\Platform\Infrastructure\HeldDelivery;
use Intakt\Core\Platform\Infrastructure\TrackedAsyncReceiver;
use Intakt\Tests\Support\SecondProcess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection as DoctrineQueue;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Process\Process;

// Every receiver and lock set is built anew on the same queue file and lock directory, as two containers on one volume would build theirs, because flock tells apart open files, not processes.
#[Group('persistence')]
#[RequiresPhpExtension('pcntl')]
#[RequiresPhpExtension('posix')]
#[CoversClass(TrackedAsyncReceiver::class)]
#[CoversClass(AsyncDeliveryLocks::class)]
#[CoversClass(HeldDelivery::class)]
#[UsesClass(DeliveryLockFailed::class)]
final class AsyncDeliveryRecoveryOnSqliteTest extends TestCase
{
    private const string DELIVERED_LONG_AGO = '2026-01-01 00:00:00';

    private string $folder;
    private MockClock $clock;

    public function testTheReceiverHoldsAFetchedDeliveryUntilItIsAcknowledged(): void
    {
        $id = $this->queued();
        $receiver = $this->receiver();

        [$envelope] = $receiver->get();
        $whileHandled = $this->heldElsewhere($id);
        $receiver->ack($envelope);

        self::assertTrue($whileHandled);
        self::assertFileDoesNotExist($this->folder.'/locks/'.$id.'.lock');
    }

    public function testTheReceiverGivesUpTheLockOfARejectedDelivery(): void
    {
        $id = $this->queued();
        $receiver = $this->receiver();

        [$envelope] = $receiver->get();
        $receiver->reject($envelope);

        self::assertFalse($this->heldElsewhere($id));
        self::assertNull($this->deliveredAt($id));
    }

    public function testASecondInstanceOnTheSameDirectorySeesALiveDeliveryAsHeldAndLeavesItsRowAlone(): void
    {
        $id = $this->queued();
        [$envelope] = $this->receiver()->get();

        $probes = [$this->heldElsewhere($id), $this->heldElsewhere($id)];
        $fetchedByTheOther = $this->receiver()->get();

        self::assertSame([true, true], $probes);
        self::assertSame([], $fetchedByTheOther);
        self::assertNotNull($this->deliveredAt($id));
        self::assertInstanceOf(HeldDelivery::class, $envelope->last(HeldDelivery::class));
    }

    public function testTheClaimShutsOutASecondClaimantWhileDoctrineHasTakenTheRowButNotYetItsLock(): void
    {
        $id = $this->queued();
        $insideTheFetch = null;
        $paused = new SerializerPausedInsideTheFetch(function () use (&$insideTheFetch, $id): void {
            $insideTheFetch ??= [
                'row delivered' => null !== $this->deliveredAt($id),
                'delivery locked' => $this->heldElsewhere($id),
                'claim taken by another' => $this->claimTakenExclusively(),
            ];
        });

        [$envelope] = $this->receiver($paused)->get();

        self::assertSame(['row delivered' => true, 'delivery locked' => false, 'claim taken by another' => false], $insideTheFetch);
        self::assertTrue($this->claimTakenExclusively());
        self::assertInstanceOf(HeldDelivery::class, $envelope->last(HeldDelivery::class));
    }

    public function testALockFailureDuringAFetchHandsOutNothingAndGivesBackTheLocksAndTheClaim(): void
    {
        $first = $this->queued();
        mkdir($this->folder.'/locks/'.$this->queued().'.lock', 0o700, true);
        $failure = null;

        try {
            $this->receiver()->get(2);
        } catch (DeliveryLockFailed $caught) {
            $failure = $caught;
        }

        self::assertInstanceOf(DeliveryLockFailed::class, $failure);
        self::assertFalse($this->heldElsewhere($first));
        self::assertTrue($this->claimTakenExclusively());
    }

    public function testARowRedeliveredWhileItsFirstConsumerStillHoldsItIsSkippedWithItsLockLeftAlone(): void
    {
        $live = $this->queued();
        [$liveEnvelope] = $this->receiver()->get();
        $this->connection()->executeStatement('UPDATE messenger_messages SET delivered_at = ? WHERE id = ?', [self::DELIVERED_LONG_AGO, $live]);
        $fresh = $this->queued();

        $fetched = $this->receiver()->get(2);

        self::assertCount(1, $fetched);
        self::assertEquals($fresh, $fetched[0]->last(TransportMessageIdStamp::class)?->getId());
        self::assertTrue($this->heldElsewhere($live));
        self::assertInstanceOf(HeldDelivery::class, $liveEnvelope->last(HeldDelivery::class));
    }

    public function testARowItsFirstConsumerAcknowledgesWhileASecondFetchDecodesItIsNotHandedOutAgain(): void
    {
        $id = $this->queued();
        $first = $this->receiver();
        [$firstEnvelope] = $first->get();
        $this->connection()->executeStatement('UPDATE messenger_messages SET delivered_at = ? WHERE id = ?', [self::DELIVERED_LONG_AGO, $id]);
        $acknowledged = false;
        $paused = new SerializerPausedInsideTheFetch(static function () use (&$acknowledged, $first, $firstEnvelope): void {
            if (!$acknowledged) {
                $acknowledged = true;
                $first->ack($firstEnvelope);
            }
        });

        $fetchedBySecond = $this->receiver($paused)->get();

        self::assertTrue($acknowledged);
        self::assertSame([], $fetchedBySecond);
        self::assertFalse($this->connection()->fetchOne('SELECT id FROM messenger_messages WHERE id = ?', [$id]));
        self::assertFalse($this->heldElsewhere($id));
    }

    public function testKeepaliveMovesTheRowsDeliveryAndItsMarkerForward(): void
    {
        $id = $this->queued();
        $receiver = $this->receiver();
        [$envelope] = $receiver->get();
        $this->connection()->executeStatement('UPDATE messenger_messages SET delivered_at = ? WHERE id = ?', [self::DELIVERED_LONG_AGO, $id]);
        $markedAtTheFetch = $this->markerTimeOf($id);
        $this->clock->sleep(600);

        $receiver->keepalive($envelope);

        self::assertGreaterThan(self::DELIVERED_LONG_AGO, $this->deliveredAt($id));
        self::assertSame($markedAtTheFetch + 600, $this->markerTimeOf($id));
    }

    // The consumer is killed and reaped only once its job runs, and the delivery is probed while that job still lives, because a lock the job inherited would outlive the consumer only then.
    public function testAChildProcessOfAKilledConsumerDoesNotKeepItsDeliveryLookingAlive(): void
    {
        $id = $this->queued();
        $jobPid = $this->folder.'/job.pid';
        $consumer = SecondProcess::forked(function (SecondProcess $consumer) use ($jobPid): string {
            $held = $this->receiver()->get();
            $job = new Process([PHP_BINARY, '-r', 'file_put_contents($argv[1].".part", (string) getmypid()); rename($argv[1].".part", $argv[1]); sleep(60);', $jobPid]);
            $job->start();
            $this->waitForFile($jobPid);
            $consumer->mark('job started');
            sleep(60);

            return count($held).' held by '.$job->getPid();
        });
        $consumer->waitFor('job started');
        $job = $this->pidIn($jobPid);

        try {
            $consumer->abandon();
            $jobAlive = posix_kill($job, 0);
            $held = $this->heldElsewhere($id);
        } finally {
            posix_kill($job, SIGKILL);
        }

        self::assertTrue($jobAlive);
        self::assertFalse($held);
    }

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/intakt-async-deliveries-'.bin2hex(random_bytes(6));
        mkdir($this->folder);
        $this->clock = new MockClock('2026-12-12 10:00:00');
        $this->queue($this->connection())->setup();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
    }

    private function queued(): string
    {
        $sent = $this->transport(new PhpSerializer())->send(new Envelope(new stdClass()));

        $id = $sent->last(TransportMessageIdStamp::class)?->getId();
        self::assertIsNumeric($id);

        return (string) $id;
    }

    private function receiver(SerializerInterface $serializer = new PhpSerializer()): TrackedAsyncReceiver
    {
        return new TrackedAsyncReceiver($this->transport($serializer), $this->locks(), $this->clock);
    }

    private function locks(): AsyncDeliveryLocks
    {
        return new AsyncDeliveryLocks($this->folder.'/locks', $this->clock);
    }

    private function heldElsewhere(string $id): bool
    {
        return new DeliveryLockProbe($this->folder.'/locks')->heldElsewhere($id);
    }

    private function deliveredAt(string $id): ?string
    {
        $deliveredAt = $this->connection()->fetchOne('SELECT delivered_at FROM messenger_messages WHERE id = ?', [$id]);

        return is_string($deliveredAt) ? $deliveredAt : null;
    }

    private function claimTakenExclusively(): bool
    {
        $claim = new LockFactory(new FlockStore($this->folder.'/locks'))->createLock(AsyncDeliveryLocks::CLAIM);
        $taken = $claim->acquire(false);

        if ($taken) {
            $claim->release();
        }

        return $taken;
    }

    private function connection(): Connection
    {
        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->folder.'/queue.db']);
    }

    private function markerTimeOf(string $id): int
    {
        clearstatcache();

        return (int) filemtime($this->folder.'/locks/'.$id.'.lock');
    }

    private function waitForFile(string $file): void
    {
        $deadline = hrtime(true) + 10_000_000_000;

        while (!is_file($file)) {
            if (hrtime(true) >= $deadline) {
                throw new RuntimeException(sprintf('The file "%s" did not appear within 10 seconds.', $file));
            }

            usleep(5_000);
        }
    }

    // Checked before any signal is sent, because posix_kill() with 0 or a negative id signals a whole process group, the test runner included.
    private function pidIn(string $file): int
    {
        $pid = file_get_contents($file);

        if (false === $pid || 1 !== preg_match('/^[1-9]\d*$/', $pid)) {
            self::fail(sprintf('The file "%s" holds no process id.', $file));
        }

        return (int) $pid;
    }

    private function transport(SerializerInterface $serializer): DoctrineTransport
    {
        return new DoctrineTransport($this->queue($this->connection()), $serializer);
    }

    private function queue(Connection $connection): DoctrineQueue
    {
        return new DoctrineQueue(['redeliver_timeout' => 5400, 'auto_setup' => false], $connection);
    }
}
