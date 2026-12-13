<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Platform\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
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
    private const string DELIVERED_AT = '2026-12-12 10:00:00';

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

    public function testListingTheLockFilesBehindAnUnsearchableParentFailsInsteadOfFindingNone(): void
    {
        $locks = $this->locksIn($this->unsearchable().'/async-deliveries');

        $this->expectException(DeliveryLockFailed::class);

        $locks->deliveriesWithLockFiles();
    }

    public function testJudgingARowBehindAnUnsearchableParentFailsInsteadOfFindingNoLock(): void
    {
        $locks = $this->locksIn($this->unsearchable().'/async-deliveries');

        $this->expectException(DeliveryLockFailed::class);

        $locks->holdWhenNoConsumerIsAlive('7', $this->deliveredAt());
    }

    public function testAMissingLockDirectoryIsMadeBeforeTheFirstHold(): void
    {
        $directory = $this->folder.'/data/locks/async-deliveries';

        $held = $this->locksIn($directory)->hold('7', $this->clock->now());
        $held->release();

        self::assertDirectoryExists($directory);
    }

    public function testASecondHoldOfAHeldDeliveryIsRefusedAndLeavesNoFileOfItsOwn(): void
    {
        $held = $this->locks()->hold('7', $this->clock->now());
        $refused = null;

        try {
            $this->locks()->hold('7', $this->clock->now());
        } catch (DeliveryLockFailed $failure) {
            $refused = $failure;
        } finally {
            $files = $this->probe()->markersOf('7');
            $held->release();
        }

        self::assertInstanceOf(DeliveryLockFailed::class, $refused);
        self::assertTrue($refused->liveElsewhere);
        self::assertCount(1, $files);
    }

    public function testAnIdThatIsNoQueueRowIsRefused(): void
    {
        $this->expectException(DeliveryLockFailed::class);

        $this->locks()->hold('../7', $this->clock->now());
    }

    public function testAHoldIsRefusedWhileAnotherProcessHoldsTheDelivery(): void
    {
        $holder = SecondProcess::forked(function (SecondProcess $holder): string {
            $held = $this->locks()->hold('7', $this->clock->now());
            $holder->mark('held');
            sleep(60);

            return $held::class;
        });
        $holder->waitFor('held');
        $refused = null;

        try {
            $this->locks()->hold('7', $this->clock->now());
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
            $held = $this->locks()->hold('7', $this->clock->now());
            $holder->mark('held');
            sleep(60);

            return $held::class;
        });
        $holder->waitFor('held');
        $holder->abandon();
        clearstatcache();
        [$marker] = $this->probe()->markersOf('7');

        self::assertSame($this->clock->now()->getTimestamp(), filemtime($marker));
        self::assertFalse($this->probe()->heldElsewhere('7'));
    }

    public function testAHoldAfterAKilledHolderTakesAFileOfItsOwnBesideTheFreeOne(): void
    {
        $abandoned = $this->abandonedFile('7', self::DELIVERED_AT);

        $held = $this->locks()->hold('7', $this->clock->now());
        $files = $this->probe()->markersOf('7');
        $held->release();

        self::assertCount(2, $files);
        self::assertSame([$abandoned], $this->probe()->markersOf('7'));
    }

    public function testAReleasedDeliveryLeavesNoMarker(): void
    {
        $this->locks()->hold('7', $this->clock->now())->release();

        self::assertSame([], $this->probe()->markersOf('7'));
    }

    public function testAMarkerThatCannotBeOpenedFailsInsteadOfBeingTakenForFree(): void
    {
        $marker = $this->abandonedFile('7', self::DELIVERED_AT);
        chmod($marker, 0o000);

        if (is_readable($marker)) {
            self::markTestSkipped('This process bypasses file permissions, so the lock file stays readable.');
        }

        $this->expectException(DeliveryLockFailed::class);

        $this->locks()->hold('7', $this->clock->now());
    }

    public function testTheLockFilesNameEachDeliveryOnceAndNotTheClaim(): void
    {
        $this->abandonedFile('7', self::DELIVERED_AT);
        $this->abandonedFile('7', self::DELIVERED_AT);
        $this->abandonedFile('12', self::DELIVERED_AT);
        $this->locks()->claimForFetch()->release();

        $deliveries = $this->locks()->deliveriesWithLockFiles();

        self::assertEqualsCanonicalizing(['7', '12'], $deliveries);
        self::assertCount(2, $deliveries);
    }

    public function testARowWithAHeldFileIsLeftAloneEvenBesideAFreeCurrentOne(): void
    {
        $this->abandonedFile('7', self::DELIVERED_AT);
        $held = $this->locks()->hold('7', $this->clock->now());

        try {
            $judged = $this->locks()->holdWhenNoConsumerIsAlive('7', $this->deliveredAt());
        } finally {
            $held->release();
        }

        self::assertNull($judged);
    }

    public function testARowWithoutALockFileIsLeftAlone(): void
    {
        self::assertSame([], $this->locks()->holdWhenNoConsumerIsAlive('7', $this->deliveredAt()));
    }

    public function testARowWhoseFreeFilesAreAllOlderThanItsDeliveryIsLeftAlone(): void
    {
        $this->abandonedFile('7', '2026-12-12 09:59:59');

        self::assertSame([], $this->locks()->holdWhenNoConsumerIsAlive('7', $this->deliveredAt()));
        self::assertFalse($this->probe()->heldElsewhere('7'));
    }

    public function testAFreeFileWrittenInTheSecondOfTheDeliveryIsProofTheConsumerIsGone(): void
    {
        $this->abandonedFile('7', '2026-12-12 09:59:59');
        $this->abandonedFile('7', self::DELIVERED_AT);

        $held = $this->locks()->holdWhenNoConsumerIsAlive('7', $this->deliveredAt());
        $whileJudged = $this->probe()->heldElsewhere('7');
        array_map(static fn (HeldDelivery $lock) => $lock->close(), $held ?? []);

        self::assertCount(2, $held ?? []);
        self::assertTrue($whileJudged);
        self::assertCount(2, $this->probe()->markersOf('7'));
    }

    public function testARowWhoseOnlyFreeFileIsASecondAheadOfTheClockIsLeftAlone(): void
    {
        $this->abandonedFile('7', '2026-12-12 10:00:01');

        self::assertSame([], $this->locks()->holdWhenNoConsumerIsAlive('7', $this->deliveredAt()));
        self::assertFalse($this->probe()->heldElsewhere('7'));
    }

    public function testAFreeFileTouchedAtTheLastSecondOfTheWindowAfterTheDeliveryIsProof(): void
    {
        $this->abandonedFile('7', '2026-12-12 10:00:10');
        $this->clock->sleep(60);

        $held = $this->locks()->holdWhenNoConsumerIsAlive('7', $this->deliveredAt());
        array_map(static fn (HeldDelivery $lock) => $lock->close(), $held ?? []);

        self::assertCount(1, $held ?? []);
    }

    public function testAFreeFileTouchedASecondAfterTheWindowAfterTheDeliveryIsLeftAlone(): void
    {
        $this->abandonedFile('7', '2026-12-12 10:00:11');
        $this->clock->sleep(60);

        self::assertSame([], $this->locks()->holdWhenNoConsumerIsAlive('7', $this->deliveredAt()));
        self::assertCount(1, $this->probe()->markersOf('7'));
    }

    public function testAHoldIsRefusedWhileAConsumerOfTheEarlierReleaseHoldsTheRowsBareLockFile(): void
    {
        mkdir($this->folder.'/locks');
        $earlier = fopen($this->folder.'/locks/7.lock', 'ce');
        self::assertIsResource($earlier);
        flock($earlier, LOCK_EX);

        try {
            $this->locks()->hold('7', $this->clock->now());
            self::fail('The hold was taken beside a held lock file of the earlier release.');
        } catch (DeliveryLockFailed $refused) {
            self::assertTrue($refused->liveElsewhere);
        } finally {
            fclose($earlier);
        }

        self::assertSame(['7'], $this->locks()->deliveriesWithLockFiles());
    }

    public function testAHoldTakenAtTheLastSecondOfTheWindowAfterItsFetchBeganIsDatedNow(): void
    {
        $fetchBegan = $this->clock->now();
        $this->clock->sleep(HeldDelivery::TOUCHED_WITHIN_SECONDS);

        $this->locks()->hold('7', $fetchBegan)->close();

        self::assertSame($this->clock->now()->getTimestamp(), $this->markerTime('7'));
    }

    // The fetch paused past redelivery_timeout, so a consumer without locks may have retaken the row in the second of this touch.
    public function testAHoldTakenASecondAfterTheWindowAfterItsFetchBeganIsDatedBackToTheFetchAndProvesNothing(): void
    {
        $fetchBegan = $this->clock->now();
        $this->clock->sleep(5460);

        $this->locks()->hold('7', $fetchBegan)->close();

        self::assertSame($fetchBegan->getTimestamp(), $this->markerTime('7'));
        self::assertSame([], $this->locks()->holdWhenNoConsumerIsAlive('7', $this->clock->now()));
    }

    public function testAHoldWhoseFetchBeganAheadOfTheClockIsDatedNow(): void
    {
        $fetchBegan = $this->clock->now()->modify('+1 minute');

        $this->locks()->hold('7', $fetchBegan)->close();

        self::assertSame($this->clock->now()->getTimestamp(), $this->markerTime('7'));
    }

    public function testRemovingIdleFilesKeepsTheFileOfALiveHold(): void
    {
        $this->abandonedFile('7', self::DELIVERED_AT);
        $held = $this->locks()->hold('7', $this->clock->now());

        $this->locks()->removeIdle('7');
        $left = $this->probe()->markersOf('7');
        $held->release();

        self::assertCount(1, $left);
        self::assertTrue($held->isAt($left[0]));
    }

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/intakt-delivery-locks-'.bin2hex(random_bytes(6));
        mkdir($this->folder);
        $this->clock = new MockClock(self::DELIVERED_AT);
    }

    protected function tearDown(): void
    {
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

    private function locks(): AsyncDeliveryLocks
    {
        return $this->locksIn($this->folder.'/locks');
    }

    private function probe(): DeliveryLockProbe
    {
        return new DeliveryLockProbe($this->folder.'/locks');
    }

    private function markerTime(string $deliveryId): int|false
    {
        clearstatcache();
        [$marker] = $this->probe()->markersOf($deliveryId);

        return filemtime($marker);
    }

    private function deliveredAt(): DateTimeImmutable
    {
        return $this->moment(self::DELIVERED_AT);
    }

    private function moment(string $utc): DateTimeImmutable
    {
        $moment = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $utc, new DateTimeZone('UTC'));
        self::assertInstanceOf(DateTimeImmutable::class, $moment);

        return $moment;
    }

    // Written by hand instead of by a killed process, because only its name, its free lock and its last touch matter to the judgement.
    private function abandonedFile(string $deliveryId, string $touchedAt): string
    {
        if (!is_dir($this->folder.'/locks')) {
            mkdir($this->folder.'/locks');
        }

        $marker = sprintf('%s/locks/%s-%s.lock', $this->folder, $deliveryId, bin2hex(random_bytes(8)));
        touch($marker, $this->moment($touchedAt)->getTimestamp());

        return $marker;
    }
}
