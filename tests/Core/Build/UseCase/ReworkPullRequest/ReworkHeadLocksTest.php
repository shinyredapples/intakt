<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Build\UseCase\ReworkPullRequest\ReworkHeadLocks;
use Intakt\Core\Git\Contract\BranchNotPushed;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\Exception\LockStorageException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\InMemoryStore;

#[CoversClass(ReworkHeadLocks::class)]
#[UsesClass(BranchNotPushed::class)]
final class ReworkHeadLocksTest extends TestCase
{
    private InMemoryStore $store;

    public function testARunClaimsAHeadItHoldsAlreadyWithoutConflictingWithItself(): void
    {
        $run = $this->locksOfARun();
        self::assertTrue($run->take('head'));

        $run->claim('head');

        self::assertFalse($this->locksOfARun()->take('head'));
    }

    public function testAClaimedHeadIsTakenForEveryOtherRunUntilTheRunReleasesIt(): void
    {
        $run = $this->locksOfARun();
        self::assertTrue($run->take('sent back'));
        $run->claim('pushed');
        $other = $this->locksOfARun();
        $while = [$other->take('sent back'), $other->take('pushed')];

        $run->release();

        self::assertSame([false, false], $while);
        self::assertSame([true, true], [$other->take('sent back'), $other->take('pushed')]);
    }

    public function testAClaimOfAHeadAnotherRunHoldsIsRefusedAsNotPushed(): void
    {
        $other = $this->locksOfARun();
        self::assertTrue($other->take('head'));
        $this->expectExceptionObject(BranchNotPushed::because('another rework run holds the new head'));

        $this->locksOfARun()->claim('head');
    }

    public function testALockStoreThatFailsAtTheClaimIsRefusedAsNotPushed(): void
    {
        $store = self::createStub(PersistingStoreInterface::class);
        $store->method('save')->willThrowException(new LockStorageException('the disk is full'));
        $this->expectException(BranchNotPushed::class);
        $this->expectExceptionMessage('The branch was not pushed: the run lock of the new head failed: ');

        new ReworkHeadLocks(new LockFactory($store), 'rework-subject')->claim('head');
    }

    protected function setUp(): void
    {
        $this->store = new InMemoryStore();
    }

    private function locksOfARun(): ReworkHeadLocks
    {
        return new ReworkHeadLocks(new LockFactory($this->store), 'rework-subject');
    }
}
