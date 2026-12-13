<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Platform;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Intakt\Core\Platform\Infrastructure\AbandonedAsyncDeliveries;
use Intakt\Core\Platform\Infrastructure\AsyncDeliveryLocks;
use Intakt\Core\Platform\Infrastructure\DeliveryLockFailed;
use Intakt\Core\Platform\Infrastructure\HeldDelivery;
use Intakt\Core\Platform\Infrastructure\TrackedAsyncReceiver;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use Intakt\Tests\Support\SecondProcess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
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
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Process\Process;

// Every receiver and lock set is built anew on the same queue file and lock directory, as two containers on one volume would build theirs, because flock tells apart open files, not processes.
#[Group('persistence')]
#[RequiresPhpExtension('pcntl')]
#[RequiresPhpExtension('posix')]
#[CoversClass(AbandonedAsyncDeliveries::class)]
#[CoversClass(TrackedAsyncReceiver::class)]
#[CoversClass(AsyncDeliveryLocks::class)]
#[CoversClass(HeldDelivery::class)]
#[UsesClass(DeliveryLockFailed::class)]
final class AsyncDeliveryRecoveryOnSqliteTest extends TestCase
{
    private const string DELIVERED_LONG_AGO = '2026-01-01 00:00:00';

    private string $folder;
    private ClockInterface $clock;

    public function testRecoveryGivesBackTheDeliveryOfAKilledConsumerBeforeTheTimeoutAndNothingOnTheNextRun(): void
    {
        $id = $this->queued();
        $this->takenByAKilledConsumer($this->clock, static function (): void {});

        $runs = [$this->recovery()->giveBack(), $this->recovery()->giveBack()];

        self::assertSame([1, 0], $runs);
        self::assertNull($this->deliveredAt($id));
        self::assertSame([], $this->probe()->markersOf($id));
        self::assertCount(1, $this->receiver()->get());
    }

    public function testTwoRecoveryAndReceiverInstancesOnOneDirectoryLeaveALiveDeliveryAloneOnRepeatedRuns(): void
    {
        $id = $this->queued();
        [$envelope] = $this->receiver()->get();
        $deliveredAt = $this->deliveredAt($id);

        $runs = [$this->recovery()->giveBack(), $this->recovery()->giveBack()];

        self::assertSame([0, 0], $runs);
        self::assertSame($deliveredAt, $this->deliveredAt($id));
        self::assertTrue($this->heldElsewhere($id));
        self::assertInstanceOf(HeldDelivery::class, $envelope->last(HeldDelivery::class));
    }

    public function testRecoveryLeavesADeliveryOfAConsumerWithoutDeliveryLocksAlone(): void
    {
        $id = $this->queued();
        $this->transport(new PhpSerializer())->get();
        $deliveredAt = $this->deliveredAt($id);

        $runs = [$this->recovery()->giveBack(), $this->recovery()->giveBack()];

        self::assertSame([0, 0], $runs);
        self::assertNotNull($deliveredAt);
        self::assertSame($deliveredAt, $this->deliveredAt($id));
    }

    public function testAStaleFileOfAKilledConsumerDoesNotGiveBackTheRowAConsumerWithoutLocksTookAgain(): void
    {
        $id = $this->queued();
        $this->takenByAKilledConsumer(new MockClock(self::DELIVERED_LONG_AGO), static function (): void {});
        $this->connection()->executeStatement('UPDATE messenger_messages SET delivered_at = ? WHERE id = ?', [self::DELIVERED_LONG_AGO, $id]);
        $this->transport(new PhpSerializer())->get();
        $retakenAt = $this->deliveredAt($id);

        $given = $this->recovery()->giveBack();

        self::assertSame(0, $given);
        self::assertGreaterThan(self::DELIVERED_LONG_AGO, $retakenAt);
        self::assertSame($retakenAt, $this->deliveredAt($id));
        self::assertSame([], $this->probe()->markersOf($id));
    }

    // Taken ten minutes ago and kept alive until now, so only the keepalive's touch lies within moments of the delivered_at that keepalive moved forward; the clock catches up with the real one Doctrine writes by, because a clock that stood still would date the touch a second before delivered_at whenever the test crossed a second.
    public function testATrackedDeliveryKeptAliveAndThenLeftByAKilledConsumerIsGivenBack(): void
    {
        $id = $this->queued();
        $clock = new ClockBehindTheRealOne(600);
        $this->takenByAKilledConsumer($clock, function (TrackedAsyncReceiver $receiver, Envelope $envelope) use ($id, $clock): void {
            $this->connection()->executeStatement('UPDATE messenger_messages SET delivered_at = ? WHERE id = ?', [self::DELIVERED_LONG_AGO, $id]);
            $clock->sleep(600);
            $receiver->keepalive($envelope);
        });
        $keptAliveAt = $this->deliveredAt($id);

        $given = $this->recovery()->giveBack();

        self::assertGreaterThan(self::DELIVERED_LONG_AGO, $keptAliveAt);
        self::assertSame(1, $given);
        self::assertNull($this->deliveredAt($id));
    }

    public function testARowAConsumerOfTheEarlierReleaseStillHoldsByItsOwnLockFileIsNotHandedOutAgain(): void
    {
        $id = $this->queued();
        $this->transport(new PhpSerializer())->get();
        $earlier = $this->heldAsTheEarlierReleaseHoldsIt($id);
        $this->connection()->executeStatement('UPDATE messenger_messages SET delivered_at = ? WHERE id = ?', [self::DELIVERED_LONG_AGO, $id]);

        $fetched = $this->receiver()->get();
        $redeliveredAt = $this->deliveredAt($id);
        $given = $this->recovery()->giveBack();
        fclose($earlier);

        self::assertSame([], $fetched);
        self::assertSame(0, $given);
        self::assertNotNull($redeliveredAt);
        self::assertSame($redeliveredAt, $this->deliveredAt($id));
    }

    public function testTheFreeLockFileOfAKilledConsumerOfTheEarlierReleaseGivesItsRowBack(): void
    {
        $id = $this->queued();
        $this->transport(new PhpSerializer())->get();
        fclose($this->heldAsTheEarlierReleaseHoldsIt($id));
        touch(sprintf('%s/locks/%s.lock', $this->folder, $id), $this->clock->now()->getTimestamp());

        $given = $this->recovery()->giveBack();

        self::assertSame(1, $given);
        self::assertNull($this->deliveredAt($id));
        self::assertFileDoesNotExist(sprintf('%s/locks/%s.lock', $this->folder, $id));
    }

    // The file of a consumer that was gone before the clock stepped back reads as written after the live retake, so only its place in the future gives it away.
    public function testAFreeFileFromAheadOfTheClockDoesNotGiveBackALiveDeliveryOfAConsumerWithoutLocks(): void
    {
        $id = $this->queued();
        $this->transport(new PhpSerializer())->get();
        $this->connection()->executeStatement('UPDATE messenger_messages SET delivered_at = ? WHERE id = ?', [self::DELIVERED_LONG_AGO, $id]);
        $this->transport(new PhpSerializer())->get();
        $retakenAt = $this->deliveredAt($id);
        touch($this->abandonedLockFile($id), $this->clock->now()->getTimestamp() + 60);

        $given = $this->recovery()->giveBack();

        self::assertSame(0, $given);
        self::assertGreaterThan(self::DELIVERED_LONG_AGO, $retakenAt);
        self::assertSame($retakenAt, $this->deliveredAt($id));
    }

    // The consumer's clock runs a minute ahead and recovery's a second further, because a clock that stepped back and caught up puts the killed consumer's file between the live retake and now, where only its distance from delivered_at gives it away.
    public function testAFileOfAConsumerKilledBeforeTheClockSteppedBackDoesNotGiveBackALiveRetakeOnceTheClockCaughtUp(): void
    {
        $id = $this->queued();
        $this->takenByAKilledConsumer(new MockClock('+1 minute', 'UTC'), static function (): void {});
        $this->connection()->executeStatement('UPDATE messenger_messages SET delivered_at = ? WHERE id = ?', [self::DELIVERED_LONG_AGO, $id]);
        $this->transport(new PhpSerializer())->get();
        $retakenAt = $this->deliveredAt($id);

        $given = $this->recovery(new MockClock('+61 seconds', 'UTC'))->giveBack();

        self::assertSame(0, $given);
        self::assertGreaterThan(self::DELIVERED_LONG_AGO, $retakenAt);
        self::assertSame($retakenAt, $this->deliveredAt($id));
    }

    // The consumer's clock starts past the timeout behind the database's and catches up inside the fetch, as a pause or a forward step between Doctrine's write and the lock would, so a consumer without locks retakes the row in the second the killed consumer's file is written.
    public function testAFetchThatPausedPastTheTimeoutBeforeItsLockDoesNotGiveBackTheLiveRetakeOfAConsumerWithoutLocks(): void
    {
        $id = $this->queued();
        $clock = new MockClock(new NativeClock('UTC')->now()->modify('-5460 seconds'));
        $retaken = false;
        $paused = new SerializerPausedInsideTheFetch(function () use (&$retaken, $clock, $id): void {
            if (!$retaken) {
                $retaken = true;
                $this->connection()->executeStatement('UPDATE messenger_messages SET delivered_at = ? WHERE id = ?', [$clock->now()->format('Y-m-d H:i:s'), $id]);
                $clock->sleep(5461);
                $this->transport(new PhpSerializer())->get();
            }
        });
        [$envelope] = $this->receiver($paused, $clock)->get();
        $envelope->last(HeldDelivery::class)?->close();
        $retakenAt = $this->deliveredAt($id);

        $given = $this->recovery(new MockClock('+2 seconds', 'UTC'))->giveBack();

        self::assertTrue($retaken);
        self::assertSame(0, $given);
        self::assertSame($retakenAt, $this->deliveredAt($id));
    }

    // Killed after it created its lock file and before it dated it, once a consumer without locks took the row again, so a file of that moment would lie inside the retake's window.
    public function testAConsumerKilledBeforeItDatedItsLockFileLeavesNoFileThatGivesBackALiveRetake(): void
    {
        $id = $this->queued();
        $this->transport(new PhpSerializer())->get();
        $begunAt = new NativeClock('UTC')->now()->modify('-5460 seconds');
        $this->connection()->executeStatement('UPDATE messenger_messages SET delivered_at = ? WHERE id = ?', [$begunAt->format('Y-m-d H:i:s'), $id]);
        $this->transport(new PhpSerializer())->get();
        $retakenAt = $this->deliveredAt($id);
        $consumer = SecondProcess::forked(function () use ($id, $begunAt): string {
            new AsyncDeliveryLocks($this->folder.'/locks', new ClockThatKillsItsProcess())->hold($id, $begunAt);

            return 'not killed';
        });
        $consumer->waitForItsEndAtMost(10);
        $consumer->abandon();

        $given = $this->recovery(new MockClock('+2 seconds', 'UTC'))->giveBack();

        self::assertSame(0, $given);
        self::assertSame($retakenAt, $this->deliveredAt($id));
        self::assertSame([], $this->probe()->markersOf($id));
    }

    // The tracked consumer resumes past the timeout, after a consumer without locks took the row again, and keeps its old envelope alive: the transport refreshes the retake's row, so a touch would date the old file into its window.
    public function testAKeepaliveThatComesPastTheTimeoutDoesNotGiveBackTheLiveRetakeOfAConsumerWithoutLocks(): void
    {
        $id = $this->queued();
        $clock = new MockClock(new NativeClock('UTC')->now()->modify('-5461 seconds'));
        $receiver = $this->receiver(new PhpSerializer(), $clock);
        [$envelope] = $receiver->get();
        $this->connection()->executeStatement('UPDATE messenger_messages SET delivered_at = ? WHERE id = ?', [$clock->now()->format('Y-m-d H:i:s'), $id]);
        $clock->sleep(5461);
        $this->transport(new PhpSerializer())->get();

        $receiver->keepalive($envelope, 5);
        $envelope->last(HeldDelivery::class)?->close();
        $keptAliveAt = $this->deliveredAt($id);
        $given = $this->recovery(new MockClock('+2 seconds', 'UTC'))->giveBack();

        self::assertSame(0, $given);
        self::assertSame($keptAliveAt, $this->deliveredAt($id));
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function keepaliveDelays(): iterable
    {
        yield 'a second inside the margin' => [TrackedAsyncReceiver::REDELIVER_TIMEOUT_SECONDS - 2 * HeldDelivery::TOUCHED_WITHIN_SECONDS - 1, TrackedAsyncReceiver::REDELIVER_TIMEOUT_SECONDS - 2 * HeldDelivery::TOUCHED_WITHIN_SECONDS - 1];
        yield 'at the margin' => [TrackedAsyncReceiver::REDELIVER_TIMEOUT_SECONDS - 2 * HeldDelivery::TOUCHED_WITHIN_SECONDS, 0];
    }

    #[DataProvider('keepaliveDelays')]
    public function testAKeepaliveTouchesTheMarkerOnlyWhileItsLastTouchLiesWithinTheMarginOfTheTimeout(int $delay, int $moved): void
    {
        $id = $this->queued();
        $clock = new MockClock('now', 'UTC');
        $receiver = $this->receiver(new PhpSerializer(), $clock);
        [$envelope] = $receiver->get();
        $markedAtTheFetch = $this->markerTimeOf($id);
        $clock->sleep($delay);

        $receiver->keepalive($envelope);

        self::assertSame($markedAtTheFetch + $moved, $this->markerTimeOf($id));
    }

    public function testADeliveryTimeWithANulByteLeavesThatRowAloneAndGivesBackTheRest(): void
    {
        $abandoned = $this->queued();
        $this->takenByAKilledConsumer($this->clock, static function (): void {});
        $malformed = $this->queued();
        $this->transport(new PhpSerializer())->get();
        $this->connection()->executeStatement('UPDATE messenger_messages SET delivered_at = ? WHERE id = ?', ["2026-02-28 00:00:00\0", $malformed]);
        $this->abandonedLockFile($malformed);

        $given = $this->recovery()->giveBack();

        self::assertSame(1, $given);
        self::assertSame("2026-02-28 00:00:00\0", $this->deliveredAt($malformed));
        self::assertNull($this->deliveredAt($abandoned));
    }

    public function testADeliveryTimeThatIsNoCalendarDateLeavesTheRowAlone(): void
    {
        $id = $this->queued();
        $this->transport(new PhpSerializer())->get();
        $this->connection()->executeStatement('UPDATE messenger_messages SET delivered_at = ? WHERE id = ?', ['2026-02-30 00:00:00', $id]);
        $this->abandonedLockFile($id);

        $given = $this->recovery()->giveBack();

        self::assertSame(0, $given);
        self::assertSame('2026-02-30 00:00:00', $this->deliveredAt($id));
    }

    public function testRecoveryLeavesAnAbandonedReviewerDeliveryAloneAndKeepsItsLockFile(): void
    {
        $id = $this->queued(new ReviewWithReviewer('reviewer-1'));
        $this->takenByAKilledConsumer($this->clock, static function (): void {});
        $deliveredAt = $this->deliveredAt($id);

        $given = $this->recovery()->giveBack();

        self::assertSame(0, $given);
        self::assertNotNull($deliveredAt);
        self::assertSame($deliveredAt, $this->deliveredAt($id));
        self::assertCount(1, $this->probe()->markersOf($id));
    }

    public function testRecoveryLeavesADeliveryWhoseMessageCannotBeDecodedAlone(): void
    {
        $id = $this->queued();
        $this->takenByAKilledConsumer($this->clock, static function (): void {});
        $this->connection()->executeStatement('UPDATE messenger_messages SET body = ? WHERE id = ?', ['not a message', $id]);

        self::assertSame(0, $this->recovery()->giveBack());
        self::assertNotNull($this->deliveredAt($id));
    }

    public function testRecoveryLeavesADeliveredRowOfTheFailedQueueAlone(): void
    {
        $failed = new DoctrineTransport(new DoctrineQueue(['queue_name' => 'failed', 'auto_setup' => false], $this->connection()), new PhpSerializer());
        $id = $this->idOf($failed->send(new Envelope(new stdClass())));
        $failed->get();
        $this->abandonedLockFile($id);

        self::assertSame(0, $this->recovery()->giveBack());
        self::assertNotNull($this->connection()->fetchOne('SELECT delivered_at FROM messenger_messages WHERE id = ?', [$id]));
    }

    public function testTheReceiverHoldsAFetchedDeliveryUntilItIsAcknowledged(): void
    {
        $id = $this->queued();
        $receiver = $this->receiver();

        [$envelope] = $receiver->get();
        $whileHandled = $this->heldElsewhere($id);
        $receiver->ack($envelope);

        self::assertTrue($whileHandled);
        self::assertSame([], $this->probe()->markersOf($id));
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
        $unreadable = $this->abandonedLockFile($this->queued());
        chmod($unreadable, 0o000);

        if (is_readable($unreadable)) {
            self::markTestSkipped('This process bypasses file permissions, so the lock file stays readable.');
        }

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
        $clock = new MockClock('now', 'UTC');
        $receiver = $this->receiver(new PhpSerializer(), $clock);
        [$envelope] = $receiver->get();
        $this->connection()->executeStatement('UPDATE messenger_messages SET delivered_at = ? WHERE id = ?', [self::DELIVERED_LONG_AGO, $id]);
        $markedAtTheFetch = $this->markerTimeOf($id);
        $clock->sleep(600);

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

    // The time Doctrine writes delivered_at by, because a current file must lie within moments after it: a frozen clock falls behind the database, one ahead of it looks like a clock that stepped back.
    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/intakt-async-deliveries-'.bin2hex(random_bytes(6));
        mkdir($this->folder);
        $this->clock = new NativeClock('UTC');
        $this->queue($this->connection())->setup();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
    }

    private function queued(object $message = new stdClass()): string
    {
        return $this->idOf($this->transport(new PhpSerializer())->send(new Envelope($message)));
    }

    private function idOf(Envelope $sent): string
    {
        $id = $sent->last(TransportMessageIdStamp::class)?->getId();
        self::assertIsNumeric($id);

        return (string) $id;
    }

    /**
     * @param Closure(TrackedAsyncReceiver, Envelope): void $whileHeld
     */
    private function takenByAKilledConsumer(ClockInterface $clock, Closure $whileHeld): void
    {
        $consumer = SecondProcess::forked(function (SecondProcess $consumer) use ($clock, $whileHeld): string {
            $receiver = $this->receiver(new PhpSerializer(), $clock);
            [$envelope] = $receiver->get();
            $whileHeld($receiver, $envelope);
            $consumer->mark('taken');
            sleep(60);

            return $envelope::class;
        });
        $consumer->waitFor('taken');
        $consumer->abandon();
    }

    private function recovery(?ClockInterface $clock = null): AbandonedAsyncDeliveries
    {
        $locks = new AsyncDeliveryLocks($this->folder.'/locks', $clock ?? $this->clock);

        return new AbandonedAsyncDeliveries($this->connection(), new PhpSerializer(), $locks, [ReviewWithReviewer::class]);
    }

    private function deliveredAt(string $id): ?string
    {
        $deliveredAt = $this->connection()->fetchOne('SELECT delivered_at FROM messenger_messages WHERE id = ?', [$id]);

        return is_string($deliveredAt) ? $deliveredAt : null;
    }

    private function probe(): DeliveryLockProbe
    {
        return new DeliveryLockProbe($this->folder.'/locks');
    }

    private function receiver(SerializerInterface $serializer = new PhpSerializer(), ?ClockInterface $clock = null): TrackedAsyncReceiver
    {
        $clock ??= $this->clock;

        return new TrackedAsyncReceiver($this->transport($serializer), new AsyncDeliveryLocks($this->folder.'/locks', $clock), $clock);
    }

    private function heldElsewhere(string $id): bool
    {
        return $this->probe()->heldElsewhere($id);
    }

    // Written by hand, because a row of the failed queue is never taken through the tracked receiver, yet recovery must still leave it alone.
    private function abandonedLockFile(string $id): string
    {
        if (!is_dir($this->folder.'/locks')) {
            mkdir($this->folder.'/locks');
        }

        $marker = sprintf('%s/locks/%s-%s.lock', $this->folder, $id, bin2hex(random_bytes(8)));
        touch($marker, $this->clock->now()->getTimestamp());

        return $marker;
    }

    // By hand, because the receiver of the earlier release is no longer in the tree, yet its consumers may still run beside this release.
    /**
     * @return resource
     */
    private function heldAsTheEarlierReleaseHoldsIt(string $id): mixed
    {
        if (!is_dir($this->folder.'/locks')) {
            mkdir($this->folder.'/locks');
        }

        $handle = fopen(sprintf('%s/locks/%s.lock', $this->folder, $id), 'ce');
        self::assertIsResource($handle);
        self::assertTrue(flock($handle, LOCK_EX | LOCK_NB));

        return $handle;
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

        [$marker] = $this->probe()->markersOf($id);

        return (int) filemtime($marker);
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
        return new DoctrineQueue(['redeliver_timeout' => TrackedAsyncReceiver::REDELIVER_TIMEOUT_SECONDS, 'auto_setup' => false], $connection);
    }
}
