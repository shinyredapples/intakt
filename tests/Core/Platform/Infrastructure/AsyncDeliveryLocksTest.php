<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Platform\Infrastructure;

use Intakt\Core\Platform\Infrastructure\AsyncDeliveryLocks;
use Intakt\Core\Platform\Infrastructure\DeliveryLockFailed;
use Intakt\Core\Platform\Infrastructure\HeldDelivery;
use Intakt\Tests\Core\Platform\DeliveryLockProbe;
use Intakt\Tests\Support\SecondProcess;
use PHPUnit\Framework\Attributes\CoversClass;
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

        $locks->hold('7');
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

        $held = $this->locksIn($directory)->hold('7');
        $held->release();

        self::assertDirectoryExists($directory);
    }

    public function testASecondHoldOfAHeldDeliveryIsRefused(): void
    {
        $held = $this->locks()->hold('7');

        try {
            $this->expectException(DeliveryLockFailed::class);
            $this->locks()->hold('7');
        } finally {
            $held->release();
        }
    }

    public function testAnIdThatIsNoQueueRowIsRefused(): void
    {
        $this->expectException(DeliveryLockFailed::class);

        $this->locks()->hold('../7');
    }

    public function testAHoldIsRefusedWhileAnotherProcessHoldsTheDelivery(): void
    {
        $holder = SecondProcess::forked(function (SecondProcess $holder): string {
            $held = $this->locks()->hold('7');
            $holder->mark('held');
            sleep(60);

            return $held::class;
        });
        $holder->waitFor('held');
        $refused = null;

        try {
            $this->locks()->hold('7');
        } catch (DeliveryLockFailed $failure) {
            $refused = $failure;
        } finally {
            $holder->abandon();
        }

        self::assertInstanceOf(DeliveryLockFailed::class, $refused);
        self::assertTrue($refused->liveElsewhere);
    }

    public function testAHolderThatDiedWithoutReleasingLeavesItsLastTouchAndNoLock(): void
    {
        $holder = SecondProcess::forked(function (SecondProcess $holder): string {
            $held = $this->locks()->hold('7');
            $holder->mark('held');
            sleep(60);

            return $held::class;
        });
        $holder->waitFor('held');
        $holder->abandon();
        clearstatcache();

        self::assertSame($this->clock->now()->getTimestamp(), filemtime($this->folder.'/locks/7.lock'));
        self::assertFalse(new DeliveryLockProbe($this->folder.'/locks')->heldElsewhere('7'));
    }

    public function testAReleasedDeliveryLeavesNoMarker(): void
    {
        $this->locks()->hold('7')->release();

        self::assertFileDoesNotExist($this->folder.'/locks/7.lock');
    }

    public function testAMarkerThatCannotBeOpenedFailsInsteadOfBeingHeld(): void
    {
        mkdir($this->folder.'/locks');
        touch($this->folder.'/locks/7.lock');
        chmod($this->folder.'/locks/7.lock', 0o000);

        if (is_writable($this->folder.'/locks/7.lock')) {
            self::markTestSkipped('This process bypasses file permissions, so the lock file stays writable.');
        }

        $this->expectException(DeliveryLockFailed::class);

        $this->locks()->hold('7');
    }

    public function testAMarkerReplacedOnEveryOpenFailsAfterABoundedNumberOfTries(): void
    {
        ShiftingLockFiles::$replacements = 1000;

        $this->expectException(DeliveryLockFailed::class);

        $this->shiftingLocks()->hold('7');
    }

    public function testAMarkerReplacedOnceIsHeldOnTheNextOpen(): void
    {
        ShiftingLockFiles::$replacements = 1;

        $held = $this->shiftingLocks()->hold('7');
        $held->release();

        self::assertSame(0, ShiftingLockFiles::$replacements);
    }

    public function testAnOpenMarkerWhoseMetadataCannotBeReadFails(): void
    {
        ShiftingLockFiles::$failingFstat = true;

        $this->expectException(DeliveryLockFailed::class);

        $this->shiftingLocks()->hold('7');
    }

    public function testAMarkerNameWhoseMetadataCannotBeReadFails(): void
    {
        ShiftingLockFiles::$failingStat = true;

        $this->expectException(DeliveryLockFailed::class);

        $this->shiftingLocks()->hold('7');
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
        return new AsyncDeliveryLocks($directory, $this->clock);
    }

    private function shiftingLocks(): AsyncDeliveryLocks
    {
        return $this->locksIn(ShiftingLockFiles::SCHEME.'://locks');
    }

    private function locks(): AsyncDeliveryLocks
    {
        return $this->locksIn($this->folder.'/locks');
    }
}
