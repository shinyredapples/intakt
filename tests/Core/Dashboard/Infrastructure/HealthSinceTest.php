<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Intakt\Core\Dashboard\Domain\HealthPiece;
use Intakt\Core\Dashboard\Domain\PieceState;
use Intakt\Core\Dashboard\Infrastructure\HealthSince;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[CoversClass(HealthSince::class)]
#[UsesClass(HealthPiece::class)]
#[UsesClass(PieceState::class)]
final class HealthSinceTest extends TestCase
{
    private ArrayAdapter $cache;

    private MockClock $clock;

    private LockFactory $locks;

    public function testABrokenPieceKeepsTheMomentItWasFirstSeenFailing(): void
    {
        $this->since()->of(HealthPiece::broken('Hub', 'Down'));
        $this->clock->sleep(120);

        self::assertSame('10:00', $this->since()->of(HealthPiece::broken('Hub', 'Down'))->since?->format('H:i'));
    }

    public function testAPieceThatWorksAgainForgetsTheMoment(): void
    {
        $this->since()->of(HealthPiece::broken('Hub', 'Down'));
        $this->since()->of(HealthPiece::working('Hub', 'Healthy.'));
        $this->clock->sleep(120);

        self::assertSame('10:02', $this->since()->of(HealthPiece::broken('Hub', 'Down'))->since?->format('H:i'));
    }

    // The second worker missed the record before the first kept it, so only the read again under the lock keeps it from writing a later time.
    public function testTheFirstFailureTimeSurvivesAWorkerThatMissedItWhileAnotherKeptIt(): void
    {
        $piece = HealthPiece::broken('Hub', 'Down');
        $first = $this->since();
        $missed = false;
        $pool = self::createStub(CacheItemPoolInterface::class);
        $pool->method('getItem')->willReturnCallback(function (string $key) use (&$missed, $first, $piece): CacheItemInterface {
            $item = $this->cache->getItem($key);
            if (!$missed) {
                $missed = true;
                $first->of($piece);
                $this->clock->sleep(60);
            }

            return $item;
        });
        $pool->method('save')->willReturnCallback($this->cache->save(...));

        $second = new HealthSince($pool, $this->clock, $this->locks)->of($piece);

        self::assertSame('10:00', $second->since?->format('H:i'));
        self::assertSame('10:00', $first->of($piece)->since?->format('H:i'));
    }

    public function testAWorkerThatFindsThePiecesLockHeldKeepsNoTimeOfItsOwn(): void
    {
        $lock = $this->locks->createLock('dashboard.health-since.'.hash('xxh128', 'Hub'));
        $lock->acquire();

        $shown = $this->since()->of(HealthPiece::broken('Hub', 'Down'));
        $lock->release();
        $this->clock->sleep(60);

        self::assertNull($shown->since);
        self::assertSame('10:01', $this->since()->of(HealthPiece::broken('Hub', 'Down'))->since?->format('H:i'));
    }

    public function testAWorkingPieceOutdatesTheFailureEvenWhileThePiecesLockIsHeld(): void
    {
        $this->since()->of(HealthPiece::broken('Hub', 'Down'));
        $lock = $this->locks->createLock('dashboard.health-since.'.hash('xxh128', 'Hub'));
        $lock->acquire();

        $this->since()->of(HealthPiece::working('Hub', 'Healthy.'));
        $lock->release();
        $this->clock->sleep(60);

        self::assertSame('10:01', $this->since()->of(HealthPiece::broken('Hub', 'Down'))->since?->format('H:i'));
    }

    public function testAPieceWorkingBeforeItsFirstFailureKeepsThatFailuresTime(): void
    {
        $this->since()->of(HealthPiece::working('Hub', 'Healthy.'));
        $this->clock->sleep(1);
        $this->since()->of(HealthPiece::broken('Hub', 'Down'));
        $this->clock->sleep(120);

        self::assertSame('10:00:01', $this->since()->of(HealthPiece::broken('Hub', 'Down'))->since?->format('H:i:s'));
    }

    // The recovery is read while the first failure's write is still in flight, so it finds nothing to forget and the late write must not outlast it.
    public function testARecoverySeenWhileTheFirstFailureIsWrittenStartsANewClockForTheNextFailure(): void
    {
        $reader = $this->since();
        $pool = self::createStub(CacheItemPoolInterface::class);
        $pool->method('getItem')->willReturnCallback($this->cache->getItem(...));
        $pool->method('save')->willReturnCallback(function (CacheItemInterface $item) use ($reader): bool {
            $this->clock->sleep(1);
            $reader->of(HealthPiece::working('Hub', 'Recovered'));

            return $this->cache->save($item);
        });
        new HealthSince($pool, $this->clock, $this->locks)->of(HealthPiece::broken('Hub', 'Down'));
        $this->clock->sleep(59);

        self::assertSame('10:01', $reader->of(HealthPiece::broken('Hub', 'Down'))->since?->format('H:i'));
    }

    protected function setUp(): void
    {
        $this->cache = new ArrayAdapter();
        $this->clock = new MockClock('2026-11-29T10:00:00Z');
        $this->locks = new LockFactory(new InMemoryStore());
    }

    private function since(): HealthSince
    {
        return new HealthSince($this->cache, $this->clock, $this->locks);
    }
}
