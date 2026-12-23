<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\BuildTask;

use Intakt\Core\Build\UseCase\BuildTask\BuildRun;
use Intakt\Core\Build\UseCase\BuildTask\LockedTaskRuns;
use Intakt\Core\Build\UseCase\BuildTask\TaskRunMarker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\InMemoryStore;

#[CoversClass(TaskRunMarker::class)]
#[CoversClass(LockedTaskRuns::class)]
#[UsesClass(BuildRun::class)]
final class TaskRunMarkerTest extends TestCase
{
    public function testATaskRunsUntilTheLastOfItsOverlappingRunsEnds(): void
    {
        $locks = new LockFactory(new InMemoryStore());
        $runs = new LockedTaskRuns($locks);
        $first = TaskRunMarker::placedFor(new BuildRun('alpha', 7, 'a'), $locks);
        $second = TaskRunMarker::placedFor(new BuildRun('alpha', 7, 'b'), $locks);

        $first->lift();
        self::assertTrue($runs->isRunning('alpha', 7));

        $second->lift();
        self::assertFalse($runs->isRunning('alpha', 7));
    }

    public function testAProbeThatNeverGivesTheLockBackLeavesTheRunUnmarkedAndDoesNotHoldItUp(): void
    {
        $locks = new LockFactory(new InMemoryStore());
        $probe = $locks->createLock(BuildRun::runLockKeyOf('alpha', 7), ttl: null);
        self::assertTrue($probe->acquire());

        TaskRunMarker::placedFor(new BuildRun('alpha', 7, 'a'), $locks)->lift();

        $probe->release();
        self::assertFalse(new LockedTaskRuns($locks)->isRunning('alpha', 7));
    }

    #[DoesNotPerformAssertions]
    public function testALockStoreThatFailsToTakeTheMarkerStopsNoRun(): void
    {
        $store = self::createStub(PersistingStoreInterface::class);
        $store->method('save')->willThrowException(new LockAcquiringException('The lock store is down.'));

        TaskRunMarker::placedFor(new BuildRun('alpha', 7, 'a'), new LockFactory($store))->lift();
    }

    #[DoesNotPerformAssertions]
    public function testALockStoreThatFailsToFreeTheMarkerKeepsTheOutcomeOfTheRun(): void
    {
        $store = self::createStub(PersistingStoreInterface::class);
        $store->method('exists')->willReturn(true);

        TaskRunMarker::placedFor(new BuildRun('alpha', 7, 'a'), new LockFactory($store))->lift();
    }
}
