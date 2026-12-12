<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Platform\Infrastructure;

use Intakt\Core\Platform\Infrastructure\AsyncDeliveryLocks;
use Intakt\Core\Platform\Infrastructure\HeldDelivery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Process\Process;
use UnexpectedValueException;

// A file lock is held per open file, so a second hold in this process stands in for another consumer's.
#[CoversClass(AsyncDeliveryLocks::class)]
#[CoversClass(HeldDelivery::class)]
final class AsyncDeliveryLocksTest extends TestCase
{
    private const string LONG_AGO = '2000-01-01 00:00:00';

    private string $directory;

    // Set back to 2000 while the row was taken again in 2001, because a consumer without delivery locks takes a row again only after redeliver_timeout.
    public function testAFreeFileWrittenBeforeTheCurrentDeliveryIsNoProofThatItWasAbandoned(): void
    {
        $locks = $this->locks();
        $this->leftByAKilledConsumer('7', 946_684_800);

        $held = $locks->holdWhenNoConsumerIsAlive('7', '2001-01-01 00:00:00');

        self::assertSame([], $held);
    }

    public function testAFreeFileWrittenInTheSecondOfTheCurrentDeliveryProvesItWasAbandoned(): void
    {
        $locks = $this->locks();
        $this->leftByAKilledConsumer('7', 978_307_200);

        $held = $locks->holdWhenNoConsumerIsAlive('7', '2001-01-01 00:00:00') ?? [];

        self::assertCount(1, $held);
        array_map(static fn (HeldDelivery $each) => $each->release(), $held);
    }

    public function testOneFreshFileAmongStaleOnesProvesTheDeliveryWasAbandoned(): void
    {
        $locks = $this->locks();
        $this->leftByAKilledConsumer('7', 946_684_800);
        $this->leftByAKilledConsumer('7', 978_307_201);

        $held = $locks->holdWhenNoConsumerIsAlive('7', '2001-01-01 00:00:00') ?? [];

        self::assertCount(2, $held);
        array_map(static fn (HeldDelivery $each) => $each->release(), $held);
    }

    public function testAHeldFileKeepsTheDeliveryAliveWhateverTheTimes(): void
    {
        $locks = $this->locks();
        $held = $locks->hold('7');
        $this->leftByAKilledConsumer('7', 978_307_200);

        self::assertNull($locks->holdWhenNoConsumerIsAlive('7', '2001-01-01 00:00:00'));
        $held->release();
    }

    #[DataProvider('deliveryTimesThatDoNotRead')]
    public function testADeliveryTimeThatDoesNotReadLeavesTheRowAlone(string $deliveredAt): void
    {
        $locks = $this->locks();
        $this->leftByAKilledConsumer('7', 978_307_200);

        self::assertSame([], $locks->holdWhenNoConsumerIsAlive('7', $deliveredAt));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function deliveryTimesThatDoNotRead(): iterable
    {
        yield 'empty' => [''];
        yield 'no time' => ['yesterday'];
        yield 'with an offset' => ['2000-01-01 00:00:00+02:00'];
        yield 'an overflowing month' => ['2000-13-01 00:00:00'];
        yield 'with microseconds' => ['2000-01-01 00:00:00.123456'];
    }

    public function testADeliveryHandedOutAgainIsHeldByBothConsumersAtOnce(): void
    {
        $locks = $this->locks();
        $first = $locks->hold('7');
        $second = $locks->hold('7');

        self::assertNull($locks->holdWhenNoConsumerIsAlive('7', self::LONG_AGO));
        $first->release();
        self::assertNull($locks->holdWhenNoConsumerIsAlive('7', self::LONG_AGO), 'the second consumer still works on it');
        $second->release();
        self::assertSame([], $locks->holdWhenNoConsumerIsAlive('7', self::LONG_AGO));
    }

    public function testADeliveryWhoseConsumersAreAllGoneIsHeldByRecoveryAlone(): void
    {
        $locks = $this->locks();
        $locks->hold('7')->release();
        $held = $locks->holdWhenNoConsumerIsAlive('7', self::LONG_AGO);

        self::assertSame([], $held);
        self::assertSame([], glob($this->directory.'/deliveries/*'));
    }

    // The hold is dropped unreleased, because a killed consumer never unlocks; its child runs on, as a job a consumer started would.
    public function testAChildProcessOfAKilledConsumerDoesNotKeepItsDeliveryLookingAlive(): void
    {
        $locks = $this->locks();
        $held = $locks->hold('7');
        $child = new Process([PHP_BINARY, '-r', 'echo "started", PHP_EOL; sleep(30);']);
        $child->start();

        try {
            $child->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'started'));
            unset($held);
            $recovered = $locks->holdWhenNoConsumerIsAlive('7', self::LONG_AGO) ?? [];

            self::assertCount(1, $recovered);
            array_map(static fn (HeldDelivery $each) => $each->release(), $recovered);
        } finally {
            $child->stop(0);
        }
    }

    public function testReleasingADeliveryTwiceIsHarmless(): void
    {
        $held = $this->locks()->hold('7');

        $held->release();
        $held->release();

        self::assertSame([], glob($this->directory.'/deliveries/*'));
    }

    #[DataProvider('idsThatAreNoRowIds')]
    public function testAnIdThatIsNoRowIdIsRefusedInsteadOfLeftWithoutALock(string $id): void
    {
        try {
            $this->locks()->hold($id);
            self::fail('A delivery that cannot be locked was handed on.');
        } catch (UnexpectedValueException) {
            self::assertSame([], glob($this->directory.'/deliveries/*'));
        }
    }

    public function testADeliveryLockThatCannotBeMadeIsRefusedInsteadOfLeftWithoutALock(): void
    {
        $directory = $this->directory.'/deliveries';
        new Filesystem()->mkdir($directory);
        chmod($directory, 0500);

        try {
            if (is_writable($directory)) {
                self::markTestSkipped('The directory stays writable for this user.');
            }

            $this->expectException(IOException::class);
            $this->locks()->hold('7');
        } finally {
            chmod($directory, 0700);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function idsThatAreNoRowIds(): iterable
    {
        yield 'no id' => [''];
        yield 'a path' => ['../7'];
        yield 'a negative number' => ['-7'];
        yield 'a uuid' => ['0f8fad5b-d9cb-469f-a165-70867728950e'];
    }

    public function testRemovingIdleLocksRemovesTheFilesOfEndedConsumersAndKeepsTheHeldOnes(): void
    {
        $locks = $this->locks();
        $held = $locks->hold('8');
        new Filesystem()->dumpFile($this->directory.'/deliveries/9-a.lock', '');

        $locks->removeIdle();

        self::assertCount(1, (array) glob($this->directory.'/deliveries/8-*.lock'));
        self::assertFileDoesNotExist($this->directory.'/deliveries/9-a.lock');
        $held->release();
    }

    public function testABracketedInstallDirectoryStillShowsALiveConsumer(): void
    {
        $locks = new AsyncDeliveryLocks($this->directory.'/in[stall]{a,b}/deliveries', new MockClock());
        $held = $locks->hold('7');
        new Filesystem()->dumpFile($this->directory.'/in[stall]{a,b}/deliveries/9-a.lock', '');

        self::assertNull($locks->holdWhenNoConsumerIsAlive('7', self::LONG_AGO));
        $locks->removeIdle();
        self::assertFileDoesNotExist($this->directory.'/in[stall]{a,b}/deliveries/9-a.lock');
        self::assertNull($locks->holdWhenNoConsumerIsAlive('7', self::LONG_AGO), 'a held lock survives the idle cleanup');
        $held->release();
        self::assertSame([], $locks->holdWhenNoConsumerIsAlive('7', self::LONG_AGO));
    }

    public function testAnUnreadableLockDirectoryStopsRecoveryInsteadOfShowingNoConsumer(): void
    {
        $locks = $this->locks();
        $held = $locks->hold('7');
        $directory = $this->directory.'/deliveries';
        chmod($directory, 0300);

        try {
            if (false !== @scandir($directory)) {
                self::markTestSkipped('The directory stays readable for this user.');
            }

            $this->expectException(IOException::class);
            $locks->holdWhenNoConsumerIsAlive('7', self::LONG_AGO);
        } finally {
            chmod($directory, 0700);
            $held->release();
        }
    }

    // Separate from the unreadable case, because a parent without search permission makes is_dir() false, as for a directory that does not exist yet, while a consumer still holds its lock inside.
    public function testALockDirectoryBehindAnUnsearchableParentStopsRecoveryInsteadOfShowingNoConsumer(): void
    {
        $parent = $this->directory.'/install';
        $locks = new AsyncDeliveryLocks($parent.'/deliveries', new MockClock());
        $held = $locks->hold('7');
        chmod($parent, 0600);
        clearstatcache();

        try {
            if (is_dir($parent.'/deliveries')) {
                self::markTestSkipped('The directory stays reachable for this user.');
            }

            $this->expectException(IOException::class);
            $locks->holdWhenNoConsumerIsAlive('7', self::LONG_AGO);
        } finally {
            chmod($parent, 0700);
            $held->release();
        }
    }

    public function testALockDirectoryThatDoesNotExistYetIsMadeAndShowsNoConsumer(): void
    {
        $locks = $this->locks();

        self::assertSame([], $locks->holdWhenNoConsumerIsAlive('7', self::LONG_AGO));
        self::assertDirectoryExists($this->directory.'/deliveries');
    }

    public function testTheClaimIsHeldUntilItIsReleased(): void
    {
        $locks = $this->locks();
        $claim = $locks->claim();
        $other = new LockFactory(new FlockStore($this->directory.'/deliveries'))->createLock('intakt-async-claim', ttl: null);

        self::assertFalse($other->acquire());
        $claim->release();
        self::assertTrue($other->acquire());
        $other->release();
    }

    // Two instances on one directory stand in for two containers on one volume, because the claim must come from that directory and not from a container's own lock store.
    public function testAClaimTakenOnTheSameDirectoryByAnotherInstanceIsWaitedForThirtySecondsAndThenRefused(): void
    {
        $claim = $this->locks()->claim();
        $clock = new MockClock('2026-12-12 10:00:00');

        try {
            new AsyncDeliveryLocks($this->directory.'/deliveries', $clock)->claim();
            self::fail('The second claim was granted while the first was held.');
        } catch (LockConflictedException) {
            self::assertSame('2026-12-12 10:00:30', $clock->now()->format('Y-m-d H:i:s'));
        } finally {
            $claim->release();
        }
    }

    public function testAClaimReleasedWithinTheWaitIsGranted(): void
    {
        $first = $this->locks();
        $claim = $first->claim();
        $claim->release();

        $second = new AsyncDeliveryLocks($this->directory.'/deliveries', new MockClock())->claim();

        self::assertTrue($second->isAcquired());
        $second->release();
    }

    public function testTheClaimsFileBesideTheDeliveriesIsNeitherAConsumerNorRemovedAsIdle(): void
    {
        $locks = $this->locks();
        $locks->claim()->release();
        $before = glob($this->directory.'/deliveries/*');

        $locks->removeIdle();

        self::assertCount(1, (array) $before);
        self::assertSame($before, glob($this->directory.'/deliveries/*'));
        self::assertSame([], $locks->holdWhenNoConsumerIsAlive('7', self::LONG_AGO));
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/intakt-delivery-locks-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    private function locks(): AsyncDeliveryLocks
    {
        return new AsyncDeliveryLocks($this->directory.'/deliveries', new MockClock());
    }

    // Made free and unreleased, because a consumer killed while it held the delivery never removes its file.
    private function leftByAKilledConsumer(string $delivery, int $writtenAt): void
    {
        $file = $this->directory.'/deliveries/'.$delivery.'-'.bin2hex(random_bytes(8)).'.lock';
        new Filesystem()->dumpFile($file, '');
        touch($file, $writtenAt);
    }
}
