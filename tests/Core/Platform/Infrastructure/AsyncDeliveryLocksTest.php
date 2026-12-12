<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Platform\Infrastructure;

use Intakt\Core\Platform\Infrastructure\AsyncDeliveryLocks;
use Intakt\Core\Platform\Infrastructure\DeliveryLockFailed;
use Intakt\Core\Platform\Infrastructure\HeldDelivery;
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

    public function testProbingBehindAnUnsearchableParentFailsInsteadOfReadingAsUnheld(): void
    {
        $locks = $this->locksIn($this->unsearchable().'/async-deliveries');

        $this->expectException(DeliveryLockFailed::class);

        $locks->lockedAt('7');
    }

    public function testClaimingBehindAnUnsearchableParentFails(): void
    {
        $locks = $this->locksIn($this->unsearchable().'/async-deliveries');

        $this->expectException(DeliveryLockFailed::class);

        $locks->claimForFetch();
    }

    public function testAMissingLockDirectoryIsMadeBeforeTheFirstProbe(): void
    {
        $directory = $this->folder.'/data/locks/async-deliveries';

        $lockedAt = $this->locksIn($directory)->lockedAt('7');

        self::assertDirectoryExists($directory);
        self::assertEquals(new MockClock('@0')->now(), $lockedAt);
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

    public function testLockedAtIsNullWhileAnotherProcessHoldsTheDelivery(): void
    {
        $holder = SecondProcess::forked(function (SecondProcess $holder): string {
            $held = $this->locks()->hold('7');
            $holder->mark('held');
            sleep(60);

            return $held::class;
        });
        $holder->waitFor('held');

        $lockedAt = $this->locks()->lockedAt('7');
        $holder->abandon();

        self::assertNull($lockedAt);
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

        self::assertEquals($this->clock->now(), $this->locks()->lockedAt('7'));
    }

    public function testAReleasedDeliveryLeavesNoMarkerAndReadsAsNeverHeld(): void
    {
        $this->locks()->hold('7')->release();

        self::assertFileDoesNotExist($this->folder.'/locks/7.lock');
        self::assertEquals(new MockClock('@0')->now(), $this->locks()->lockedAt('7'));
    }

    public function testAMarkerThatCannotBeReadFailsInsteadOfReadingAsUnheld(): void
    {
        $this->locks()->lockedAt('7');
        touch($this->folder.'/locks/7.lock');
        chmod($this->folder.'/locks/7.lock', 0o000);

        $this->expectException(DeliveryLockFailed::class);

        $this->locks()->lockedAt('7');
    }

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/intakt-delivery-locks-'.bin2hex(random_bytes(6));
        mkdir($this->folder);
        $this->clock = new MockClock('2026-12-12 10:00:00');
    }

    protected function tearDown(): void
    {
        if (is_dir($this->folder.'/closed')) {
            chmod($this->folder.'/closed', 0o700);
        }

        new Filesystem()->remove($this->folder);
    }

    private function locksIn(string $directory): AsyncDeliveryLocks
    {
        return new AsyncDeliveryLocks($directory, $this->clock);
    }

    private function unsearchable(): string
    {
        mkdir($this->folder.'/closed');
        chmod($this->folder.'/closed', 0o600);

        return $this->folder.'/closed';
    }

    private function locks(): AsyncDeliveryLocks
    {
        return $this->locksIn($this->folder.'/locks');
    }
}
