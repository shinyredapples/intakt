<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Infrastructure\ClosedChangeHeads;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;

// Two connections, because one connection never waits for its own lock; the second gives up after a short lock wait, so a lock the listing should not hold fails the test instead of hanging it. SQLite has one write lock for the whole file, so there a round start waits for the listing's commit, and one lock cannot deadlock.
#[Group('persistence')]
#[CoversClass(ClosedChangeHeads::class)]
#[UsesClass(ReviewLaneHeads::class)]
#[UsesClass(PushedHead::class)]
final class ClosedChangeHeadsLockTest extends KernelTestCase
{
    private const string HEAD = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private ?Connection $second = null;

    public function testTheListingsForgetLeavesAnOpenChangesEntryFreeForARoundStartToDelete(): void
    {
        $this->queue($this->first(), '7');
        $this->queue($this->first(), '8');
        $this->first()->beginTransaction();
        new ClosedChangeHeads($this->manager())->forget('alpha', [new ChangeId('7')], []);

        try {
            $taken = $this->roundStartTakes('7');
            $waited = false;
        } catch (LockWaitTimeoutException) {
            $waited = true;
        }
        $this->first()->commit();
        $taken = $waited ? $this->roundStartTakes('7') : $taken;

        self::assertSame([$this->onSqlite(), 1, []], [$waited, $taken, $this->entries()]);
    }

    public function testAnEntryCommittedAfterTheListingsSnapshotIsForgottenWhenItsChangeIsKnownClosed(): void
    {
        $this->queue($this->first(), '7');
        // SQLite's reader holds back every commit until its transaction ends, so there the entry can only commit before the snapshot.
        if ($this->onSqlite()) {
            $this->queue($this->second(), '8');
        }
        $this->first()->beginTransaction();
        $this->first()->fetchOne('SELECT COUNT(*) FROM review_lane_head');
        if (!$this->onSqlite()) {
            $this->queue($this->second(), '8');
        }

        new ClosedChangeHeads($this->manager())->forget('alpha', [new ChangeId('7')], [new ChangeId('8')]);
        $this->first()->commit();

        self::assertSame([['alpha', '7']], $this->entries());
    }

    protected function setUp(): void
    {
        EmptyDatabase::rowsIn(self::getContainer());
    }

    protected function tearDown(): void
    {
        $this->second?->close();

        parent::tearDown();
    }

    private function first(): Connection
    {
        return $this->manager()->getConnection();
    }

    private function onSqlite(): bool
    {
        return $this->first()->getDatabasePlatform() instanceof SQLitePlatform;
    }

    private function roundStartTakes(string $change): int|string
    {
        return $this->second()->executeStatement('DELETE FROM review_lane_head WHERE project = ? AND change_id = ?', ['alpha', $change]);
    }

    private function queue(Connection $connection, string $change): void
    {
        new ReviewLaneHeads(new EntityManager($connection, $this->manager()->getConfiguration()))->queue(new PushedHead('alpha', new ChangeId($change), new CommitId(self::HEAD)), new MockClock('2026-12-06 10:00:00 UTC')->now());
    }

    private function manager(): EntityManagerInterface
    {
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManager::class, $manager);

        return $manager;
    }

    private function second(): Connection
    {
        if (!$this->second instanceof Connection) {
            $this->second = DriverManager::getConnection($this->first()->getParams());
            $platform = $this->second->getDatabasePlatform();
            $this->second->executeStatement(match (true) {
                $platform instanceof SQLitePlatform => 'PRAGMA busy_timeout = 0',
                $platform instanceof PostgreSQLPlatform => "SET lock_timeout = '200ms'",
                default => 'SET SESSION innodb_lock_wait_timeout = 1',
            });
        }

        return $this->second;
    }

    /**
     * @return list<list<mixed>>
     */
    private function entries(): array
    {
        return $this->first()->fetchAllNumeric('SELECT project, change_id FROM review_lane_head ORDER BY project, change_id');
    }
}
