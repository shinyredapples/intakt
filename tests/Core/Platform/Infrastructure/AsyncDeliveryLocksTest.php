<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Platform\Infrastructure;

use Intakt\Core\Platform\Infrastructure\AsyncDeliveryLocks;
use Intakt\Core\Platform\Infrastructure\DeliveryLockFailed;
use Intakt\Core\Platform\Infrastructure\HeldDelivery;
use Intakt\Tests\Core\Platform\DeliveryLockProbe;
use Intakt\Tests\Support\SecondProcess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

#[RequiresPhpExtension('pcntl')]
#[RequiresPhpExtension('posix')]
#[CoversClass(AsyncDeliveryLocks::class)]
#[CoversClass(HeldDelivery::class)]
#[CoversClass(DeliveryLockFailed::class)]
final class AsyncDeliveryLocksTest extends TestCase
{
    private string $folder;
    private MockClock $clock;

    public function testHoldingBehindAnUnsearchableParentFails(): void
    {
        $locks = $this->locksIn($this->unsearchable().'/async-deliveries');

        $this->expectException(DeliveryLockFailed::class);

        $locks->hold('7', $this->clock->now());
    }

    public function testClaimingBehindAnUnsearchableParentFails(): void
    {
        $locks = $this->locksIn($this->unsearchable().'/async-deliveries');

        $this->expectException(DeliveryLockFailed::class);

        $locks->claimForFetch();
    }

    public function testAMissingLockDirectoryIsMadeBeforeTheFirstHold(): void
    {
        $directory = $this->folder.'/data/locks/async-deliveries';

        $held = $this->locksIn($directory)->hold('7', $this->clock->now());
        $held->release();

        self::assertDirectoryExists($directory);
    }

    public function testASecondHoldOfAHeldDeliveryIsRefused(): void
    {
        $held = $this->hold('7');

        try {
            $this->expectException(DeliveryLockFailed::class);
            $this->hold('7');
        } finally {
            $held->release();
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function idsThatAreNoQueueRow(): iterable
    {
        yield 'a path' => ['../7'];
        yield 'a NUL byte' => ["7\0"];
        yield 'a trailing newline' => ["7\n"];
        yield 'nothing' => [''];
    }

    #[DataProvider('idsThatAreNoQueueRow')]
    public function testAnIdThatIsNoQueueRowIsRefused(string $id): void
    {
        $this->expectException(DeliveryLockFailed::class);

        $this->locks()->hold($id, $this->clock->now());
    }

    public function testAHeldDeliveryIsDatedWithTheTimeAfterTheTransportAnswered(): void
    {
        $askedAt = $this->clock->now();
        $this->clock->sleep(9.5);

        $this->locks()->hold('7', $askedAt);

        self::assertSame('2026-12-12 10:00:09', file_get_contents($this->markerOf('7')));
    }

    public function testAHoldThatTakesTheWholeTouchWindowLeavesTheDeliveryUndated(): void
    {
        mkdir($this->folder.'/locks');
        file_put_contents($this->markerOf('7'), '2026-12-12 09:00:00');
        $askedAt = $this->clock->now();
        $this->clock->sleep(10);

        $this->locks()->hold('7', $askedAt);

        self::assertSame('', file_get_contents($this->markerOf('7')));
    }

    public function testAHoldWhoseTransportCallTookTheWholeWindowIsLeftUndatedThoughTheWallClockWentBack(): void
    {
        $monotonicClock = new MockClock('2026-12-12 10:00:00');
        $askedAt = $monotonicClock->now();
        $monotonicClock->sleep(10);
        $this->clock->sleep(5);

        new AsyncDeliveryLocks($this->folder.'/locks', $this->clock, 5400, $monotonicClock)->hold('7', $askedAt);

        self::assertSame('', file_get_contents($this->markerOf('7')));
    }

    public function testAHoldIsDatedOnTheWallClockWhileTheWindowIsMeasuredOnTheMonotonicClock(): void
    {
        $monotonicClock = new MockClock('2026-12-12 08:00:00');
        $askedAt = $monotonicClock->now();
        $monotonicClock->sleep(9.5);

        new AsyncDeliveryLocks($this->folder.'/locks', $this->clock, 5400, $monotonicClock)->hold('7', $askedAt);

        self::assertSame('2026-12-12 10:00:00', file_get_contents($this->markerOf('7')));
    }

    // The process is suspended for a minute right at the wall-clock read, so a date read before that last monotonic reading would land far past the row's delivered_at.
    public function testAHoldSuspendedBetweenItsClockReadingsIsLeftUndated(): void
    {
        $monotonicClock = new MockClock('2026-12-12 08:00:00');
        $askedAt = $monotonicClock->now();
        $wallClock = new ClockPausedWhenRead($this->clock, $monotonicClock, 60);

        new AsyncDeliveryLocks($this->folder.'/locks', $wallClock, 5400, $monotonicClock)->hold('7', $askedAt);

        self::assertSame('', file_get_contents($this->markerOf('7')));
    }

    public function testAHoldAskedAfterTheClockReadsIsLeftUndated(): void
    {
        $askedAt = $this->clock->now()->modify('+1 second');

        $this->locks()->hold('7', $askedAt);

        self::assertSame('', file_get_contents($this->markerOf('7')));
    }

    public function testAHoldIsRefusedWhileAnotherProcessHoldsTheDelivery(): void
    {
        $holder = SecondProcess::forked(function (SecondProcess $holder): string {
            $held = $this->hold('7');
            $holder->mark('held');
            sleep(60);

            return $held::class;
        });
        $holder->waitFor('held');
        $refused = null;

        try {
            $this->hold('7');
        } catch (DeliveryLockFailed $failure) {
            $refused = $failure;
        } finally {
            $holder->abandon();
        }

        self::assertInstanceOf(DeliveryLockFailed::class, $refused);
        self::assertTrue($refused->liveElsewhere);
    }

    public function testAHolderThatDiedWithoutReleasingLeavesItsLastDateAndNoLock(): void
    {
        $holder = SecondProcess::forked(function (SecondProcess $holder): string {
            $held = $this->hold('7');
            $holder->mark('held');
            sleep(60);

            return $held::class;
        });
        $holder->waitFor('held');
        $holder->abandon();

        self::assertSame('2026-12-12 10:00:00', file_get_contents($this->markerOf('7')));
        self::assertFalse(new DeliveryLockProbe($this->folder.'/locks')->heldElsewhere('7'));
    }

    public function testAReleasedDeliveryLeavesNoMarkerAndNoLockFile(): void
    {
        $this->hold('7')->release();

        self::assertFileDoesNotExist($this->markerOf('7'));
        self::assertFileDoesNotExist($this->lockOf('7'));
    }

    // The earlier release locked the same <id>.lock name with flock(LOCK_EX) in another process, so this is its worker handling the row past the redeliver timeout.
    public function testAHoldIsRefusedWhileAWorkerOfTheEarlierReleaseLocksTheDelivery(): void
    {
        $earlierWorker = SecondProcess::forked(function (SecondProcess $earlierWorker): string {
            mkdir($this->folder.'/locks');
            $handle = fopen($this->earlierReleaseLockOf('7'), 'ce');
            $locked = false !== $handle && flock($handle, LOCK_EX | LOCK_NB);
            $earlierWorker->mark('held');
            sleep(60);

            return $locked ? 'locked' : 'not locked';
        });
        $earlierWorker->waitFor('held');
        $refused = null;

        try {
            $this->hold('7');
        } catch (DeliveryLockFailed $failure) {
            $refused = $failure;
        } finally {
            $earlierWorker->abandon();
        }

        self::assertInstanceOf(DeliveryLockFailed::class, $refused);
        self::assertTrue($refused->liveElsewhere);
        self::assertFileDoesNotExist($this->markerOf('7'));
    }

    public function testAFreeLockFileAnEarlierReleaseLeftIsHeldAndRemovedOnRelease(): void
    {
        mkdir($this->folder.'/locks');
        touch($this->earlierReleaseLockOf('7'));

        $held = $this->hold('7');
        $whileHeld = new DeliveryLockProbe($this->folder.'/locks')->heldElsewhere('7');
        $held->release();

        self::assertTrue($whileHeld);
        self::assertFileDoesNotExist($this->earlierReleaseLockOf('7'));
    }

    public function testAMarkerThatCannotBeOpenedFailsAndGivesBackItsLock(): void
    {
        mkdir($this->folder.'/locks');
        touch($this->markerOf('7'));
        chmod($this->markerOf('7'), 0o000);

        if (is_writable($this->markerOf('7'))) {
            self::markTestSkipped('This process bypasses file permissions, so the marker stays writable.');
        }

        try {
            $this->hold('7');
            self::fail('The hold was expected to fail.');
        } catch (DeliveryLockFailed) {
        }

        self::assertFileDoesNotExist($this->lockOf('7'));
        self::assertFalse(new DeliveryLockProbe($this->folder.'/locks')->heldElsewhere('7'));
    }

    public function testALockFileThatCannotBeOpenedFailsInsteadOfBeingHeld(): void
    {
        mkdir($this->folder.'/locks');
        touch($this->lockOf('7'));
        chmod($this->lockOf('7'), 0o000);

        if (is_writable($this->lockOf('7'))) {
            self::markTestSkipped('This process bypasses file permissions, so the lock file stays writable.');
        }

        $this->expectException(DeliveryLockFailed::class);

        $this->hold('7');
    }

    public function testAMarkerReplacedOnEveryOpenFailsAfterABoundedNumberOfTries(): void
    {
        $this->expectException(DeliveryLockFailed::class);

        $this->shiftingLocks(ShiftingLockFiles::ALWAYS_REPLACED)->hold('7', $this->clock->now());
    }

    public function testAMarkerReplacedOnceIsHeldOnTheNextOpen(): void
    {
        $held = $this->shiftingLocks(ShiftingLockFiles::REPLACED_ONCE)->hold('7', $this->clock->now());
        $held->release();

        self::assertFileExists($this->folder.'/'.ShiftingLockFiles::REPLACED_MARK);
    }

    public function testAnOpenMarkerWhoseMetadataCannotBeReadFails(): void
    {
        $this->expectException(DeliveryLockFailed::class);

        $this->shiftingLocks(ShiftingLockFiles::FAILING_FSTAT)->hold('7', $this->clock->now());
    }

    public function testAMarkerNameWhoseMetadataCannotBeReadFails(): void
    {
        $this->expectException(DeliveryLockFailed::class);

        $this->shiftingLocks(ShiftingLockFiles::FAILING_STAT)->hold('7', $this->clock->now());
    }

    public function testAMarkerWhoseDateCannotBeWrittenFailsAndIsGivenBack(): void
    {
        try {
            $this->shiftingLocks(ShiftingLockFiles::FAILING_WRITE)->hold('7', $this->clock->now());
            self::fail('The hold was expected to fail.');
        } catch (DeliveryLockFailed) {
        }

        self::assertSame(
            "removed 7.delivered\nremoved 7.lock\nunlocked 7.lock\n",
            file_get_contents($this->folder.'/'.ShiftingLockFiles::GIVEN_BACK),
        );
    }

    protected function setUp(): void
    {
        ShiftingLockFiles::register();
        $this->folder = sys_get_temp_dir().'/intakt-delivery-locks-'.bin2hex(random_bytes(6));
        mkdir($this->folder);
        $this->clock = new MockClock('2026-12-12 10:00:00');
    }

    protected function tearDown(): void
    {
        ShiftingLockFiles::unregister();

        if (is_dir($this->folder.'/closed')) {
            chmod($this->folder.'/closed', 0o700);
        }

        new Filesystem()->remove($this->folder);
    }

    private function unsearchable(): string
    {
        mkdir($this->folder.'/closed');
        chmod($this->folder.'/closed', 0o600);

        if (is_executable($this->folder.'/closed')) {
            self::markTestSkipped('This process bypasses directory permissions, so the parent stays searchable.');
        }

        return $this->folder.'/closed';
    }

    private function locksIn(string $directory): AsyncDeliveryLocks
    {
        return new AsyncDeliveryLocks($directory, $this->clock, 5400, $this->clock);
    }

    private function hold(string $deliveryId): HeldDelivery
    {
        return $this->locks()->hold($deliveryId, $this->clock->now());
    }

    private function markerOf(string $deliveryId): string
    {
        return DeliveryLockProbe::markerIn($this->folder.'/locks', $deliveryId);
    }

    private function lockOf(string $deliveryId): string
    {
        return DeliveryLockProbe::lockIn($this->folder.'/locks', $deliveryId);
    }

    private function earlierReleaseLockOf(string $deliveryId): string
    {
        return DeliveryLockProbe::earlierReleaseLockIn($this->folder.'/locks', $deliveryId);
    }

    private function shiftingLocks(string $mode): AsyncDeliveryLocks
    {
        return $this->locksIn(ShiftingLockFiles::directory($mode, $this->folder));
    }

    private function locks(): AsyncDeliveryLocks
    {
        return $this->locksIn($this->folder.'/locks');
    }
}
