<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Platform;

use Closure;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Platform\Contract\AbandonedDeliveryHolds;
use Intakt\Core\Platform\Infrastructure\AsyncDeliveryLocks;
use Intakt\Core\Platform\Infrastructure\DeliveryLockFailed;
use Intakt\Core\Platform\Infrastructure\HeldDelivery;
use Intakt\Core\Platform\Infrastructure\TrackedAsyncReceiver;
use Intakt\Core\Platform\Infrastructure\TransportCallStart;
use Intakt\Core\Platform\UseCase\RecoverAsyncDeliveries\AbandonedAsyncDeliveries;
use Intakt\Core\Review\UseCase\RunReviewRound\AbandonedReviewerHolds;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use Intakt\Tests\Support\Log\LogRecords;
use Intakt\Tests\Support\Log\RecordingLogger;
use Intakt\Tests\Support\SecondProcess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use ReflectionClass;
use RuntimeException;
use stdClass;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection as DoctrineQueue;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Worker;
use Symfony\Component\Process\Process;
use Throwable;

// Every receiver and lock set is built anew on the same queue file and lock directory, as two containers on one volume would build theirs, because flock tells apart open files, not processes.
#[Group('persistence')]
#[RequiresPhpExtension('pcntl')]
#[RequiresPhpExtension('posix')]
#[CoversClass(TrackedAsyncReceiver::class)]
#[CoversClass(AsyncDeliveryLocks::class)]
#[CoversClass(HeldDelivery::class)]
#[CoversClass(TransportCallStart::class)]
#[CoversClass(AbandonedAsyncDeliveries::class)]
#[UsesClass(DeliveryLockFailed::class)]
#[UsesClass(ReviewWithReviewer::class)]
#[UsesClass(AbandonedReviewerHolds::class)]
final class AsyncDeliveryRecoveryOnSqliteTest extends TestCase
{
    private const string DELIVERED_LONG_AGO = '2026-01-01 00:00:00';
    private const string FETCHED_AT = '2026-12-12 10:00:00';
    private const int REDELIVER_TIMEOUT = 5400;

    // The last whole second a keepalive may start, because the cutoff is the redeliver timeout less four touch windows.
    private const int LAST_KEEPALIVE = 5359;

    private const float RECOVERY_TIMEOUT = 120.0;

    // Two recoveries run while the live consumer waits, so its wait must outlast both of their timeouts and the reads of the queue around them.
    private const float WAIT_FOR_TWO_RECOVERIES = 2 * self::RECOVERY_TIMEOUT + 10.0;

    private string $folder;
    private MockClock $clock;

    // A property, because the bus that stands in for the handler is built before the worker it calls back into.
    private ?Worker $worker = null;

    public function testTheReceiverHoldsAFetchedDeliveryUntilItIsAcknowledged(): void
    {
        $id = $this->queued();
        $receiver = $this->receiver();

        [$envelope] = $receiver->get();
        $whileHandled = $this->heldElsewhere($id);
        $receiver->ack($envelope);

        self::assertTrue($whileHandled);
        self::assertFileDoesNotExist($this->markerOf($id));
        self::assertFileDoesNotExist(DeliveryLockProbe::lockIn($this->folder.'/locks', $id));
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

    public function testAnAcknowledgementTheTransportFailsStillGivesUpTheLock(): void
    {
        $id = $this->queued();
        $receiver = $this->receiver();
        [$envelope] = $receiver->get();
        $this->connection()->executeStatement('DROP TABLE messenger_messages');

        try {
            $receiver->ack($envelope);
            self::fail('The acknowledgement was expected to fail.');
        } catch (TransportException) {
        }

        self::assertFalse($this->heldElsewhere($id));
        self::assertFileDoesNotExist($this->markerOf($id));
    }

    public function testARejectionTheTransportFailsStillGivesUpTheLock(): void
    {
        $id = $this->queued();
        $receiver = $this->receiver();
        [$envelope] = $receiver->get();
        $this->connection()->executeStatement('DROP TABLE messenger_messages');

        try {
            $receiver->reject($envelope);
            self::fail('The rejection was expected to fail.');
        } catch (TransportException) {
        }

        self::assertFalse($this->heldElsewhere($id));
        self::assertFileDoesNotExist($this->markerOf($id));
    }

    public function testAFetchedDeliveryIsDatedNoEarlierThanDoctrineMarkedItsRowDelivered(): void
    {
        $id = $this->queued();

        $this->receiverOnTheSystemClock()->get();

        self::assertNotNull($this->deliveredAt($id));
        self::assertGreaterThanOrEqual($this->deliveredAt($id), $this->markerDateOf($id));
    }

    public function testAFetchThatTakesTheWholeTouchWindowLeavesItsDeliveryUndated(): void
    {
        $id = $this->queued();
        $slow = new SerializerPausedInsideTheFetch(fn () => $this->clock->sleep(10));

        $fetched = $this->receiver($slow)->get();

        self::assertCount(1, $fetched);
        self::assertTrue($this->heldElsewhere($id));
        self::assertSame('', $this->markerDateOf($id));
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
        mkdir($this->markerOf($this->queued()), 0o700, true);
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
        $this->deliveredLongAgo($live);
        $fresh = $this->queued();

        $fetched = $this->receiver()->get(2);

        self::assertCount(1, $fetched);
        self::assertEquals($fresh, $fetched[0]->last(TransportMessageIdStamp::class)?->getId());
        self::assertTrue($this->heldElsewhere($live));
        self::assertInstanceOf(HeldDelivery::class, $liveEnvelope->last(HeldDelivery::class));
    }

    // The earlier release locked <id>.lock with flock(LOCK_EX) on its own open file, as this lock does, so a handle of this process stands in for its worker.
    public function testARowAWorkerOfTheEarlierReleaseStillHoldsIsSkippedAfterItsRedeliveryTimeout(): void
    {
        $live = $this->queued();
        $this->transport(new PhpSerializer())->get();
        $earlierWorker = $this->lockedAsTheEarlierRelease($live);
        $this->deliveredLongAgo($live);
        $fresh = $this->queued();

        try {
            $fetched = $this->receiver()->get(2);
            $stillHeld = $this->heldElsewhere($live);
        } finally {
            fclose($earlierWorker);
        }

        self::assertCount(1, $fetched);
        self::assertEquals($fresh, $fetched[0]->last(TransportMessageIdStamp::class)?->getId());
        self::assertTrue($stillHeld);
        self::assertFileDoesNotExist($this->markerOf($live));
    }

    public function testAWorkerOfTheEarlierReleaseCannotLockARowThisReleaseHolds(): void
    {
        $id = $this->queued();
        $held = $this->receiver()->get();
        $earlierWorker = fopen(DeliveryLockProbe::earlierReleaseLockIn($this->folder.'/locks', $id), 'ce');
        self::assertIsResource($earlierWorker);

        try {
            $locked = flock($earlierWorker, LOCK_EX | LOCK_NB);
        } finally {
            fclose($earlierWorker);
        }

        self::assertCount(1, $held);
        self::assertFalse($locked);
    }

    public function testAKeepaliveRefusedPastTheCutoffIsLoggedByTheWorkerWhileTheHandlerGoesOn(): void
    {
        $id = $this->queued();
        touch($this->folder.'/log');
        $records = new LogRecords($this->folder.'/log');
        $handled = [];
        $bus = new BusHandlingWithAProbe(function () use (&$handled): void {
            $this->clock->sleep(self::LAST_KEEPALIVE + 1);
            $handled[] = 'keepalive alarm';
            $this->worker?->keepalive(null);
            $handled[] = 'handler finished';
            $this->worker?->stop();
        });
        $this->worker = new Worker(['async' => $this->receiver()], $bus, null, new RecordingLogger($records), null, $this->clock);

        $this->worker->run(['sleep' => 0]);

        self::assertSame(['keepalive alarm', 'handler finished'], $handled);
        self::assertContains(
            ['level' => LogLevel::WARNING, 'message' => sprintf('Keepalive request failed: %s', DeliveryLockFailed::pastKeepaliveCutoff($id)->getMessage()), 'traced' => true],
            $records->all(),
        );
        self::assertContains(['level' => LogLevel::INFO, 'message' => 'stdClass was handled successfully (acknowledging to transport).'], $records->all());
        self::assertFalse($this->connection()->fetchOne('SELECT id FROM messenger_messages WHERE id = ?', [$id]));
        self::assertFalse($this->heldElsewhere($id));
    }

    public function testARowItsFirstConsumerAcknowledgesWhileASecondFetchDecodesItIsNotHandedOutAgain(): void
    {
        $id = $this->queued();
        $first = $this->receiver();
        [$firstEnvelope] = $first->get();
        $this->deliveredLongAgo($id);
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
        $this->deliveredLongAgo($id);
        $this->clock->sleep(600);

        $receiver->keepalive($envelope);

        self::assertGreaterThan(self::DELIVERED_LONG_AGO, $this->deliveredAt($id));
        self::assertSame('2026-12-12 10:10:00', $this->markerDateOf($id));
    }

    public function testKeepaliveMovesTheRowBeforeItRedatesTheMarker(): void
    {
        $id = $this->queued();
        $seen = null;
        $receiver = $this->probedReceiver(function () use (&$seen, $id): void {
            $seen = ['delivered at' => $this->deliveredAt($id), 'marker' => $this->markerDateOf($id)];
        });
        [$envelope] = $receiver->get();
        $this->deliveredLongAgo($id);
        $this->clock->sleep(600);

        $receiver->keepalive($envelope);

        self::assertIsArray($seen);
        self::assertGreaterThan(self::DELIVERED_LONG_AGO, $seen['delivered at']);
        self::assertSame('', $seen['marker']);
        self::assertSame('2026-12-12 10:10:00', $this->markerDateOf($id));
    }

    // The transport fails after it moved delivered_at, as a consumer killed at that point would leave it, so the fetch's date must not still stand for the moved delivery.
    public function testAKeepaliveTheTransportFailsLeavesTheMarkerUndated(): void
    {
        $id = $this->queued();
        $receiver = $this->probedReceiver(static fn () => throw new RuntimeException('The transport failed after the update.'));
        [$envelope] = $receiver->get();
        $this->deliveredLongAgo($id);

        try {
            $receiver->keepalive($envelope);
            self::fail('The failed keepalive was expected to be reported.');
        } catch (RuntimeException) {
        }

        self::assertGreaterThan(self::DELIVERED_LONG_AGO, $this->deliveredAt($id));
        self::assertSame('', $this->markerDateOf($id));
    }

    public function testAKeepaliveJustInsideTheTouchWindowRedatesTheMarker(): void
    {
        $id = $this->queued();
        $receiver = $this->probedReceiver(fn () => $this->clock->sleep(9.999));
        [$envelope] = $receiver->get();

        $receiver->keepalive($envelope);

        self::assertSame('2026-12-12 10:00:09', $this->markerDateOf($id));
    }

    public function testAKeepaliveThatTakesTheWholeTouchWindowLeavesTheMarkerUndated(): void
    {
        $id = $this->queued();
        $receiver = $this->probedReceiver(fn () => $this->clock->sleep(10));
        [$envelope] = $receiver->get();
        $this->deliveredLongAgo($id);

        try {
            $receiver->keepalive($envelope);
            self::fail('The late keepalive was expected to be reported.');
        } catch (DeliveryLockFailed) {
        }

        self::assertGreaterThan(self::DELIVERED_LONG_AGO, $this->deliveredAt($id));
        self::assertSame('', $this->markerDateOf($id));
    }

    // Doctrine's keepalive writes delivered_at in the second the fetch dated the marker, so the fetch's date would read as written at or after the keepalive's delivery.
    public function testALateKeepaliveInTheSecondOfItsFetchLeavesNoDateThatMatchesTheRow(): void
    {
        $id = $this->queued();
        $receiver = $this->probedReceiver(function () use ($id): void {
            $this->connection()->executeStatement('UPDATE messenger_messages SET delivered_at = ? WHERE id = ?', [self::FETCHED_AT, $id]);
            $this->clock->sleep(10);
        });
        [$envelope] = $receiver->get();

        try {
            $receiver->keepalive($envelope);
            self::fail('The late keepalive was expected to be reported.');
        } catch (DeliveryLockFailed) {
        }

        self::assertSame(self::FETCHED_AT, $this->deliveredAt($id));
        self::assertSame('', $this->markerDateOf($id));
    }

    // The wall clock steps five seconds back during an eleven-second keepalive, so only the monotonic clock sees the whole window pass.
    public function testAKeepaliveThatTakesTheWholeTouchWindowIsRefusedThoughTheWallClockWentBack(): void
    {
        $id = $this->queued();
        $monotonicClock = new MockClock(self::FETCHED_AT);
        $receiver = $this->receiverOn(new TransportProbedAfterKeepalive($this->transport(new PhpSerializer()), function () use ($monotonicClock): void {
            $monotonicClock->sleep(11);
            $this->clock->sleep(6);
        }), $this->clock, $monotonicClock);
        [$envelope] = $receiver->get();

        try {
            $receiver->keepalive($envelope);
            self::fail('The late keepalive was expected to be refused.');
        } catch (DeliveryLockFailed) {
        }

        self::assertSame('', $this->markerDateOf($id));
    }

    // The wall clock steps eight seconds forward during a three-second keepalive, so only the wall clock sees the date land a whole window after the row's delivered_at.
    public function testAKeepaliveDuringWhichTheWallClockStepsPastTheTouchWindowIsRefused(): void
    {
        $id = $this->queued();
        $monotonicClock = new MockClock(self::FETCHED_AT);
        $receiver = $this->receiverOn(new TransportProbedAfterKeepalive($this->transport(new PhpSerializer()), function () use ($monotonicClock): void {
            $monotonicClock->sleep(3);
            $this->clock->sleep(11);
        }), $this->clock, $monotonicClock);
        [$envelope] = $receiver->get();

        try {
            $receiver->keepalive($envelope);
            self::fail('The keepalive was expected to be refused.');
        } catch (DeliveryLockFailed) {
        }

        self::assertSame('', $this->markerDateOf($id));
    }

    // The consumer is suspended for a minute right after the reading its cutoff check uses, so the transport's fast update may land after the delivery it was allowed for expired.
    public function testAKeepaliveSuspendedBetweenItsCutoffCheckAndTheTransportLeavesTheMarkerUndated(): void
    {
        $id = $this->queued();
        $monotonicClock = new MockClock(self::FETCHED_AT);
        $wallClock = new WallClockSuspendedAfterItsNextRead($this->clock, $monotonicClock, 60);
        $receiver = $this->receiverOn($this->transport(new PhpSerializer()), $wallClock, $monotonicClock);
        [$envelope] = $receiver->get();
        $wallClock->arm();

        try {
            $receiver->keepalive($envelope);
            self::fail('The suspended keepalive was expected to be refused.');
        } catch (DeliveryLockFailed) {
        }

        self::assertSame('', $this->markerDateOf($id));
    }

    public function testAKeepaliveJustBeforeTheCutoffRefreshesTheDelivery(): void
    {
        $id = $this->queued();
        $receiver = $this->receiver();
        [$envelope] = $receiver->get();
        $this->deliveredLongAgo($id);
        $this->clock->sleep(self::LAST_KEEPALIVE + 0.999);

        $receiver->keepalive($envelope);

        self::assertGreaterThan(self::DELIVERED_LONG_AGO, $this->deliveredAt($id));
        self::assertSame('2026-12-12 11:29:19', $this->markerDateOf($id));
    }

    public function testAKeepaliveAtTheCutoffLeavesTheRowAndItsMarkerAlone(): void
    {
        $id = $this->queued();
        $receiver = $this->receiver();
        [$envelope] = $receiver->get();
        $this->deliveredLongAgo($id);
        $this->clock->sleep(self::LAST_KEEPALIVE + 1);

        try {
            $receiver->keepalive($envelope);
            self::fail('The keepalive at the cutoff was expected to be refused.');
        } catch (DeliveryLockFailed) {
        }

        self::assertSame(self::DELIVERED_LONG_AGO, $this->deliveredAt($id));
        self::assertSame(self::FETCHED_AT, $this->markerDateOf($id));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unusableMarkerDates(): iterable
    {
        yield 'no date' => [''];
        yield 'a date that is not on the calendar' => ['2026-02-30 10:00:00'];
        yield 'a date followed by a NUL byte' => ["2026-12-12 10:00:00\0"];
        yield 'a date followed by a newline' => ["2026-12-12 10:00:00\n"];
        yield 'a date with a time zone' => ['2026-12-12T10:00:00+00:00'];
    }

    #[DataProvider('unusableMarkerDates')]
    public function testAKeepaliveWhoseMarkerHoldsNoUsableDateLeavesTheRowAlone(string $date): void
    {
        $id = $this->queued();
        $receiver = $this->receiver();
        [$envelope] = $receiver->get();
        $this->deliveredLongAgo($id);
        file_put_contents($this->markerOf($id), $date);

        try {
            $receiver->keepalive($envelope);
            self::fail('The keepalive was expected to be refused.');
        } catch (DeliveryLockFailed) {
        }

        self::assertSame(self::DELIVERED_LONG_AGO, $this->deliveredAt($id));
        self::assertTrue($this->heldElsewhere($id));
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
        self::assertFileExists(DeliveryLockProbe::lockIn($this->folder.'/locks', $id));
        self::assertSame(self::FETCHED_AT, $this->markerDateOf($id));
    }

    public function testRecoveryGivesBackTheDeliveryOfAKilledConsumerBeforeItsRedeliveryTimeout(): void
    {
        $id = $this->queued();
        $this->killedConsumer();

        $givenBack = $this->recovery()->giveBack();

        self::assertSame(1, $givenBack);
        self::assertNull($this->deliveredAt($id));
        self::assertFileDoesNotExist(DeliveryLockProbe::lockIn($this->folder.'/locks', $id));
        self::assertFileDoesNotExist($this->markerOf($id));
        self::assertCount(1, $this->receiverOnTheSystemClock()->get());
    }

    public function testTwoRecoveryAndReceiverInstancesOnTheSameDirectoryLeaveALiveDeliveryAlone(): void
    {
        $id = $this->queued();
        [$envelope] = $this->receiverOnTheSystemClock()->get();
        $deliveredAt = $this->deliveredAt($id);

        $givenBack = [$this->recovery()->giveBack(), $this->recovery()->giveBack()];
        $fetchedByTheOther = $this->receiverOnTheSystemClock()->get();

        self::assertSame([0, 0], $givenBack);
        self::assertSame([], $fetchedByTheOther);
        self::assertSame($deliveredAt, $this->deliveredAt($id));
        self::assertTrue($this->heldElsewhere($id));
        self::assertInstanceOf(HeldDelivery::class, $envelope->last(HeldDelivery::class));
    }

    // The row was left by a killed consumer and timed out, so a second consumer takes it again; recovery is tried while Doctrine has marked it delivered and the receiver has not yet locked it.
    public function testRecoveryCannotRunWhileDoctrineHasDeliveredARowWhoseLockTheReceiverHasNotYetTaken(): void
    {
        $id = $this->queued();
        $this->killedConsumer();
        $this->deliveredLongAgo($id);
        file_put_contents($this->markerOf($id), self::DELIVERED_LONG_AGO);
        $insideTheFetch = null;
        $paused = new SerializerPausedInsideTheFetch(function () use (&$insideTheFetch, $id): void {
            $insideTheFetch ??= ['row delivered again' => self::DELIVERED_LONG_AGO !== $this->deliveredAt($id), 'recovery' => $this->recoveryOutcome()];
        });

        [$envelope] = $this->receiverOn($this->transport($paused), new NativeClock())->get();
        $deliveredAt = $this->deliveredAt($id);
        $afterTheFetch = $this->recovery()->giveBack();

        self::assertSame(['row delivered again' => true, 'recovery' => 'refused'], $insideTheFetch);
        self::assertSame(0, $afterTheFetch);
        self::assertSame($deliveredAt, $this->deliveredAt($id));
        self::assertInstanceOf(HeldDelivery::class, $envelope->last(HeldDelivery::class));
    }

    public function testRecoveryLeavesADeliveryOfAConsumerWithoutDeliveryLocksAlone(): void
    {
        $id = $this->queued();
        $this->transport(new PhpSerializer())->get();
        $deliveredAt = $this->deliveredAt($id);

        $givenBack = [$this->recovery()->giveBack(), $this->recovery()->giveBack()];

        self::assertSame([0, 0], $givenBack);
        self::assertNotNull($deliveredAt);
        self::assertSame($deliveredAt, $this->deliveredAt($id));
    }

    // The killed consumer's fetch is aged with its row, because a row is handed out again only a redeliver timeout after the fetch that dated its marker; the worker of the earlier release takes no lock and leaves that free lock file in place.
    public function testRecoveryLeavesARowAWorkerOfTheEarlierReleaseTookAgainOverAStaleLockAlone(): void
    {
        $id = $this->queued();
        $this->killedConsumer();
        $this->deliveredLongAgo($id);
        file_put_contents($this->markerOf($id), self::DELIVERED_LONG_AGO);
        $this->transport(new PhpSerializer())->get();
        $deliveredAt = $this->deliveredAt($id);

        $givenBack = $this->recovery()->giveBack();

        self::assertSame(0, $givenBack);
        self::assertNotSame(self::DELIVERED_LONG_AGO, $deliveredAt);
        self::assertSame($deliveredAt, $this->deliveredAt($id));
    }

    // The fetch is aged ten minutes before the keepalive, so only the keepalive's date can match the row's delivered_at it moved.
    public function testATrackedDeliveryKeptAliveAndThenLeftByAKilledConsumerIsGivenBack(): void
    {
        $id = $this->queued();
        $this->killedConsumer(function (TrackedAsyncReceiver $receiver, Envelope $envelope) use ($id): void {
            $tenMinutesAgo = new NativeClock()->now()->modify('-600 seconds')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $this->connection()->executeStatement('UPDATE messenger_messages SET delivered_at = ? WHERE id = ?', [$tenMinutesAgo, $id]);
            file_put_contents($this->markerOf($id), $tenMinutesAgo);
            $receiver->keepalive($envelope);
        });
        $keptAliveAt = $this->deliveredAt($id);
        $markerDate = $this->markerDateOf($id);

        $givenBack = $this->recovery()->giveBack();

        self::assertNotNull($keptAliveAt);
        self::assertGreaterThanOrEqual($keptAliveAt, $markerDate);
        self::assertSame(1, $givenBack);
        self::assertNull($this->deliveredAt($id));
    }

    // The consumer keeps the row alive and dies between the recovery's read of the row and its lock, so only a read under the lock sees the date its marker carries.
    public function testADeliveryKeptAliveAndAbandonedWhileRecoveryHasItListedIsStillGivenBack(): void
    {
        $id = $this->queued();
        $consumer = SecondProcess::forked(function (SecondProcess $consumer) use ($id): string {
            $receiver = $this->receiverOnTheSystemClock();
            [$envelope] = $receiver->get();
            $consumer->mark('fetched');
            $consumer->waitFor('go');
            $tenMinutesAgo = new NativeClock()->now()->modify('-600 seconds')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $this->connection()->executeStatement('UPDATE messenger_messages SET delivered_at = ? WHERE id = ?', [$tenMinutesAgo, $id]);
            file_put_contents($this->markerOf($id), $tenMinutesAgo);
            $receiver->keepalive($envelope);
            $consumer->mark('kept');
            sleep(60);

            return 'not killed';
        });
        $consumer->waitFor('fetched');
        $this->connection()->executeStatement('UPDATE messenger_messages SET delivered_at = ? WHERE id = ?', [new NativeClock()->now()->modify('-1200 seconds')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'), $id]);
        $listedAt = $this->deliveredAt($id);
        $recovery = $this->recoveryIn($this->folder.'/locks', new SerializerPausedInsideTheFetch(static function () use ($consumer): void {
            $consumer->mark('go');
            $consumer->waitFor('kept');
            $consumer->abandon();
        }));

        $givenBack = $recovery->giveBack();

        self::assertNotNull($listedAt);
        self::assertSame(1, $givenBack);
        self::assertNull($this->deliveredAt($id));
    }

    public function testTheCommandTheContainerStartRunsGivesBackAKilledConsumersDeliveryBeforeItsRedeliveryTimeout(): void
    {
        $id = $this->queued();
        $this->killedConsumer();

        $output = $this->recoveryTheContainerStartRuns();

        self::assertStringContainsString('Deliveries given back to the async queue: 1.', $output);
        self::assertNull($this->deliveredAt($id));
        self::assertCount(1, $this->receiverOnTheSystemClock()->get());
    }

    // The live consumer stays blocked after its fetch through both runs, as a consumer of the same start would be while a second container on the volume starts.
    public function testTheCommandTheContainerStartRunsTwiceLeavesALiveConsumersDeliveryAndLockAlone(): void
    {
        $abandoned = $this->queued();
        $this->killedConsumer();
        $live = $this->queued();
        $consumer = SecondProcess::forked(function (SecondProcess $consumer): string {
            $held = $this->receiverOnTheSystemClock()->get();
            $consumer->mark('fetched');
            $consumer->waitFor('recovered twice', self::WAIT_FOR_TWO_RECOVERIES);

            return count($held).' held';
        });
        $consumer->waitFor('fetched');
        $deliveredAt = $this->deliveredAt($live);

        try {
            $first = $this->recoveryTheContainerStartRuns();
            $afterTheFirst = [$this->deliveredAt($live), $this->heldElsewhere($live)];
            $second = $this->recoveryTheContainerStartRuns();
            $afterTheSecond = [$this->deliveredAt($live), $this->heldElsewhere($live)];
        } finally {
            $consumer->mark('recovered twice');
        }

        $recoveries = sprintf("The first recovery printed:\n%s\nThe second recovery printed:\n%s", $first, $second);
        self::assertSame('1 held', $consumer->outcome(), $recoveries);
        self::assertStringContainsString('Deliveries given back to the async queue: 1.', $first, $recoveries);
        self::assertStringContainsString('Deliveries given back to the async queue: 0.', $second, $recoveries);
        self::assertNull($this->deliveredAt($abandoned), $recoveries);
        self::assertNotNull($deliveredAt, $recoveries);
        self::assertSame([$deliveredAt, true], $afterTheFirst, $recoveries);
        self::assertSame([$deliveredAt, true], $afterTheSecond, $recoveries);
    }

    public function testRecoveryEndsTheHoldsOfAReviewerDeliveryItGivesBackInsideTheSameTransaction(): void
    {
        $id = $this->queuedReviewer();
        $this->killedConsumer();
        $holds = new RecordedDeliveryHolds();

        $givenBack = $this->recoveryIn($this->folder.'/locks', holds: $holds)->giveBack();

        self::assertSame(1, $givenBack);
        self::assertNull($this->deliveredAt($id));
        self::assertSame([[ReviewWithReviewer::class, $id, true]], $holds->ended);
    }

    public function testAHoldThatCannotBeEndedKeepsItsDeliveryAndTheProofForTheNextRun(): void
    {
        $id = $this->queuedReviewer();
        $this->killedConsumer();
        $deliveredAt = $this->deliveredAt($id);

        try {
            $this->recoveryIn($this->folder.'/locks', holds: RecordedDeliveryHolds::failing())->giveBack();
            self::fail('The recovery was expected to fail.');
        } catch (RuntimeException) {
        }

        $kept = [$this->deliveredAt($id), is_file(DeliveryLockProbe::lockIn($this->folder.'/locks', $id)), is_file($this->markerOf($id))];
        $afterTheFailure = $this->recovery()->giveBack();

        self::assertNotNull($deliveredAt);
        self::assertSame([$deliveredAt, true, true], $kept);
        self::assertSame(1, $afterTheFailure);
        self::assertNull($this->deliveredAt($id));
    }

    public function testTwoRecoveriesEndNoHoldOfALiveReviewerDelivery(): void
    {
        $id = $this->queuedReviewer();
        [$envelope] = $this->receiverOnTheSystemClock()->get();
        $deliveredAt = $this->deliveredAt($id);
        $holds = new RecordedDeliveryHolds();

        $givenBack = [$this->recoveryIn($this->folder.'/locks', holds: $holds)->giveBack(), $this->recoveryIn($this->folder.'/locks', holds: $holds)->giveBack()];

        self::assertInstanceOf(HeldDelivery::class, $envelope->last(HeldDelivery::class));
        self::assertSame([0, 0], $givenBack);
        self::assertSame([], $holds->ended);
        self::assertSame($deliveredAt, $this->deliveredAt($id));
    }

    // Built without its constructor, because that is how a body written by a release whose class had another shape decodes: with no reviewer id.
    public function testARecoveryGivesBackAReviewerDeliveryWithoutAReviewerIdAndTheAbandonedDeliveryAfterIt(): void
    {
        $withoutAnId = $this->queuedEnvelope(new Envelope(new ReflectionClass(ReviewWithReviewer::class)->newInstanceWithoutConstructor()));
        $after = $this->queued();
        $this->killedConsumer();
        $this->killedConsumer();
        $holds = new AbandonedReviewerHolds(self::createStub(EntityManagerInterface::class), $this->clock);

        $givenBack = $this->recoveryIn($this->folder.'/locks', holds: $holds)->giveBack();

        self::assertSame(2, $givenBack);
        self::assertSame([null, null], [$this->deliveredAt($withoutAnId), $this->deliveredAt($after)]);
    }

    public function testRecoveryLeavesARowWhoseBodyDoesNotDecodeAloneWithItsFiles(): void
    {
        $id = $this->queued();
        $this->killedConsumer();
        $this->connection()->executeStatement('UPDATE messenger_messages SET body = ? WHERE id = ?', ['not a serialized message', $id]);
        $deliveredAt = $this->deliveredAt($id);
        $markerDate = $this->markerDateOf($id);
        $holds = new RecordedDeliveryHolds();

        $givenBack = $this->recoveryIn($this->folder.'/locks', holds: $holds)->giveBack();

        self::assertSame(0, $givenBack);
        self::assertSame([], $holds->ended);
        self::assertSame($deliveredAt, $this->deliveredAt($id));
        self::assertFileExists(DeliveryLockProbe::lockIn($this->folder.'/locks', $id));
        self::assertSame($markerDate, $this->markerDateOf($id));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function markersThatProveNothing(): iterable
    {
        yield 'no date' => [''];
        yield 'a date that is not on the calendar' => ['2026-02-30 10:00:00'];
        yield 'a date followed by a NUL byte' => ["2026-12-12 10:00:00\0"];
        yield 'a date before the delivery' => [self::DELIVERED_LONG_AGO];
        yield 'a date past the touch window of the delivery' => ['2099-01-01 00:00:00'];
    }

    #[DataProvider('markersThatProveNothing')]
    public function testAFreeLockWhoseMarkerProvesNothingLeavesItsRowToTheTimeoutAndIsRemoved(string $date): void
    {
        $id = $this->queued();
        $this->killedConsumer();
        file_put_contents($this->markerOf($id), $date);
        $deliveredAt = $this->deliveredAt($id);

        $givenBack = $this->recovery()->giveBack();

        self::assertSame(0, $givenBack);
        self::assertSame($deliveredAt, $this->deliveredAt($id));
        self::assertFileDoesNotExist(DeliveryLockProbe::lockIn($this->folder.'/locks', $id));
        self::assertFileDoesNotExist($this->markerOf($id));
    }

    public function testARecoveryWhoseUpdateFailsKeepsTheProofForTheNextRun(): void
    {
        $id = $this->queued();
        $this->killedConsumer();
        $this->connection()->executeStatement('CREATE TRIGGER refuse_give_back BEFORE UPDATE ON messenger_messages BEGIN SELECT RAISE(ABORT, \'database is locked\'); END');

        try {
            $this->recovery()->giveBack();
            self::fail('The recovery was expected to fail.');
        } catch (Throwable) {
        }

        $this->connection()->executeStatement('DROP TRIGGER refuse_give_back');
        $afterTheFailure = $this->recovery()->giveBack();

        self::assertSame(1, $afterTheFailure);
        self::assertNull($this->deliveredAt($id));
    }

    public function testTheFreeLockOfARowThatIsGoneIsRemoved(): void
    {
        $id = $this->queued();
        $this->killedConsumer();
        $this->connection()->executeStatement('DELETE FROM messenger_messages WHERE id = ?', [$id]);

        $givenBack = $this->recovery()->giveBack();

        self::assertSame(0, $givenBack);
        self::assertFileDoesNotExist(DeliveryLockProbe::lockIn($this->folder.'/locks', $id));
        self::assertFileDoesNotExist($this->markerOf($id));
    }

    public function testRecoveryWithAnUnsearchableLockDirectoryFailsAndLeavesTheQueueAlone(): void
    {
        $id = $this->queued();
        $this->killedConsumer();
        $deliveredAt = $this->deliveredAt($id);
        chmod($this->folder.'/locks', 0o600);

        if (is_executable($this->folder.'/locks')) {
            self::markTestSkipped('This process bypasses directory permissions, so the lock directory stays searchable.');
        }

        try {
            $this->recovery()->giveBack();
            self::fail('The recovery was expected to fail.');
        } catch (DeliveryLockFailed) {
        }

        self::assertSame($deliveredAt, $this->deliveredAt($id));
    }

    public function testRecoveryUnderAnUnsearchableParentFailsAndLeavesTheQueueAlone(): void
    {
        $id = $this->queued();
        $this->transport(new PhpSerializer())->get();
        $deliveredAt = $this->deliveredAt($id);
        mkdir($this->folder.'/closed');
        chmod($this->folder.'/closed', 0o600);

        if (is_executable($this->folder.'/closed')) {
            self::markTestSkipped('This process bypasses directory permissions, so the parent stays searchable.');
        }

        try {
            $this->recoveryIn($this->folder.'/closed/locks')->giveBack();
            self::fail('The recovery was expected to fail.');
        } catch (DeliveryLockFailed) {
        }

        self::assertSame($deliveredAt, $this->deliveredAt($id));
    }

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/intakt-async-deliveries-'.bin2hex(random_bytes(6));
        mkdir($this->folder);
        $this->clock = new MockClock(self::FETCHED_AT);
        $this->queue($this->connection())->setup();
    }

    protected function tearDown(): void
    {
        foreach ([$this->folder.'/locks', $this->folder.'/closed'] as $directory) {
            if (is_dir($directory)) {
                chmod($directory, 0o700);
            }
        }

        new Filesystem()->remove($this->folder);
    }

    // On the system clock, because the marker's date is compared with the delivered_at Doctrine writes from it.
    /**
     * @param ?Closure(TrackedAsyncReceiver, Envelope): void $beforeTheKill
     */
    private function killedConsumer(?Closure $beforeTheKill = null): void
    {
        $consumer = SecondProcess::forked(function (SecondProcess $consumer) use ($beforeTheKill): string {
            $receiver = $this->receiverOnTheSystemClock();
            [$envelope] = $receiver->get();

            if ($beforeTheKill instanceof Closure) {
                $beforeTheKill($receiver, $envelope);
            }

            $consumer->mark('fetched');
            sleep(60);

            return 'not killed';
        });
        $consumer->waitFor('fetched');
        $consumer->abandon();
    }

    private function recovery(): AbandonedAsyncDeliveries
    {
        return $this->recoveryIn($this->folder.'/locks');
    }

    // On a clock of its own, because only the recovery's pauses while it waits for the claim read it, and a test must not wait for them.
    private function recoveryIn(string $directory, SerializerInterface $serializer = new PhpSerializer(), AbandonedDeliveryHolds $holds = new RecordedDeliveryHolds()): AbandonedAsyncDeliveries
    {
        $doctrine = self::createStub(ManagerRegistry::class);
        $doctrine->method('getConnection')->willReturn($this->connection());
        $clock = new MockClock(self::FETCHED_AT);

        return new AbandonedAsyncDeliveries(
            $doctrine,
            'doctrine://default',
            $serializer,
            new AsyncDeliveryLocks($directory, $clock, self::REDELIVER_TIMEOUT, $clock),
            $holds,
        );
    }

    // The command docker/entrypoint.sh runs, in a kernel of its own on this queue; the test kernel keeps its delivery locks under its share directory, so that place is linked to the directory every receiver here uses.
    private function recoveryTheContainerStartRuns(): string
    {
        $filesystem = new Filesystem();

        // Under test/, because the kernel's share directory is APP_SHARE_DIR followed by its environment.
        if (!is_link($this->folder.'/share/test/locks/async-deliveries')) {
            $filesystem->mkdir([$this->folder.'/locks', $this->folder.'/share/test/locks']);
            $filesystem->symlink($this->folder.'/locks', $this->folder.'/share/test/locks/async-deliveries');
        }

        $recovery = new Process([PHP_BINARY, 'bin/console', 'intakt:messenger:recover-async-deliveries', '--no-interaction'], dirname(__DIR__, 3), [
            'APP_ENV' => 'test',
            'DATABASE_URL' => 'sqlite:///'.$this->folder.'/queue.db',
            'MESSENGER_TRANSPORT_DSN' => 'doctrine://default',
            'APP_SHARE_DIR' => $this->folder.'/share',
            // Its own, because the compiled container keeps the share directory it was built with.
            'APP_CACHE_DIR' => $this->folder.'/cache',
            'APP_LOG_DIR' => $this->folder.'/log',
            // Cleared, because Dotenv lets its files override every variable this list names, and the runner's own Dotenv may have named the ones above.
            'SYMFONY_DOTENV_VARS' => false,
        ]);
        $recovery->setTimeout(self::RECOVERY_TIMEOUT);
        $recovery->run();

        self::assertTrue($recovery->isSuccessful(), $recovery->getErrorOutput().$recovery->getOutput());

        return $recovery->getOutput();
    }

    private function recoveryOutcome(): string
    {
        try {
            return sprintf('%d given back', $this->recovery()->giveBack());
        } catch (DeliveryLockFailed) {
            return 'refused';
        }
    }

    private function queued(): string
    {
        return $this->queuedEnvelope(new Envelope(new stdClass()));
    }

    private function queuedEnvelope(Envelope $envelope): string
    {
        $sent = $this->transport(new PhpSerializer())->send($envelope);

        $id = $sent->last(TransportMessageIdStamp::class)?->getId();
        self::assertIsNumeric($id);

        return (string) $id;
    }

    private function queuedReviewer(): string
    {
        $sent = $this->transport(new PhpSerializer())->send(new Envelope(new ReviewWithReviewer('reviewer-1')));

        $id = $sent->last(TransportMessageIdStamp::class)?->getId();
        self::assertIsNumeric($id);

        return (string) $id;
    }

    private function receiver(SerializerInterface $serializer = new PhpSerializer()): TrackedAsyncReceiver
    {
        return $this->receiverOn($this->transport($serializer), $this->clock);
    }

    /**
     * @param Closure(): void $probe
     */
    private function probedReceiver(Closure $probe): TrackedAsyncReceiver
    {
        return $this->receiverOn(new TransportProbedAfterKeepalive($this->transport(new PhpSerializer()), $probe), $this->clock);
    }

    // On the system clock, because only then do the marker's date and Doctrine's delivered_at come from the same clock.
    private function receiverOnTheSystemClock(): TrackedAsyncReceiver
    {
        return $this->receiverOn($this->transport(new PhpSerializer()), new NativeClock());
    }

    private function receiverOn(ListableReceiverInterface&MessageCountAwareInterface $transport, ClockInterface $clock, ?ClockInterface $monotonicClock = null): TrackedAsyncReceiver
    {
        return new TrackedAsyncReceiver($transport, new AsyncDeliveryLocks($this->folder.'/locks', $clock, self::REDELIVER_TIMEOUT, $monotonicClock ?? $clock));
    }

    private function heldElsewhere(string $id): bool
    {
        return new DeliveryLockProbe($this->folder.'/locks')->heldElsewhere($id);
    }

    private function markerOf(string $id): string
    {
        return DeliveryLockProbe::markerIn($this->folder.'/locks', $id);
    }

    private function markerDateOf(string $id): string
    {
        $date = file_get_contents($this->markerOf($id));

        return false === $date ? throw new RuntimeException(sprintf('The marker of %s cannot be read.', $id)) : $date;
    }

    private function deliveredAt(string $id): ?string
    {
        $deliveredAt = $this->connection()->fetchOne('SELECT delivered_at FROM messenger_messages WHERE id = ?', [$id]);

        return is_string($deliveredAt) ? $deliveredAt : null;
    }

    private function deliveredLongAgo(string $id): void
    {
        $this->connection()->executeStatement('UPDATE messenger_messages SET delivered_at = ? WHERE id = ?', [self::DELIVERED_LONG_AGO, $id]);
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
        return new DoctrineQueue(['redeliver_timeout' => self::REDELIVER_TIMEOUT, 'auto_setup' => false], $connection);
    }

    /**
     * @return resource
     */
    private function lockedAsTheEarlierRelease(string $id): mixed
    {
        if (!is_dir($this->folder.'/locks')) {
            mkdir($this->folder.'/locks');
        }

        $handle = fopen(DeliveryLockProbe::earlierReleaseLockIn($this->folder.'/locks', $id), 'ce');
        self::assertIsResource($handle);
        self::assertTrue(flock($handle, LOCK_EX | LOCK_NB));

        return $handle;
    }
}
