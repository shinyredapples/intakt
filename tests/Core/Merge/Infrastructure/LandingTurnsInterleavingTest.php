<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge\Infrastructure;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Merge\Contract\LandingNotChanged;
use Intakt\Core\Merge\Contract\LandingRelease;
use Intakt\Core\Merge\Domain\ChangeHead;
use Intakt\Core\Merge\Domain\LandingSlot;
use Intakt\Core\Merge\Domain\ReadyHead;
use Intakt\Core\Merge\Infrastructure\LandingJobLocks;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Core\Merge\Infrastructure\LandingTurns;
use Intakt\Core\Merge\UseCase\HandReadyHead\HandReadyHead;
use Intakt\Core\Merge\UseCase\Land\Land;
use Intakt\Core\Merge\UseCase\Land\LandHandler;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Tests\Core\Merge\LandingRig;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Uid\Uuid;

// Two connections to the test database, so a competing worker sees only what the first one committed, as it would on PostgreSQL, MySQL and MariaDB. The competitor runs in a forced order, right before the first worker commits; when it has to wait for a lock, it gives up after a short wait and runs again once the first worker committed, as it would after waiting.
#[Group('persistence')]
#[CoversClass(LandingSlots::class)]
#[CoversClass(LandingTurns::class)]
#[UsesClass(HandReadyHead::class)]
#[UsesClass(LandHandler::class)]
#[UsesClass(LandingJobLocks::class)]
#[UsesClass(Land::class)]
#[UsesClass(LandingSlot::class)]
#[UsesClass(ChangeHead::class)]
#[UsesClass(ReadyHead::class)]
#[UsesClass(LandingRelease::class)]
#[UsesClass(LandingNotChanged::class)]
final class LandingTurnsInterleavingTest extends KernelTestCase
{
    private const string FIRST = '1111111111111111111111111111111111111111';
    private const string SECOND = '2222222222222222222222222222222222222222';

    private LandingRig $rig;

    private Connection $first;

    private Connection $second;

    public function testAHeadHandedOffWhileTheHolderGivesTheSlotBackTakesTheFreedSlot(): void
    {
        $this->rig->hand('alpha', '7', self::FIRST);

        $this->beforeTheFirstWorkerCommits(
            fn () => $this->rig->hand('alpha', '8', self::SECOND),
            fn (): bool => $this->secondWorker()->release('alpha', new ChangeId('7'), LandingRelease::NoLongerReady),
        );

        self::assertSame(['8', []], [$this->rig->holderOf('alpha'), $this->rig->waitingIn('alpha')]);
    }

    public function testAWaitingHeadThatStopsBeingReadyWhileTheHolderLandsIsNotPromoted(): void
    {
        $this->rig->hand('alpha', '7', self::FIRST);
        $this->rig->hand('alpha', '8', self::SECOND);

        $this->beforeTheFirstWorkerCommits(
            fn (): bool => $this->rig->queue()->release('alpha', new ChangeId('8'), LandingRelease::NoLongerReady),
            fn () => $this->secondLanding()(new Land('alpha', '7', self::FIRST, 1)),
        );

        self::assertSame([null, []], [$this->rig->holderOf('alpha'), $this->rig->waitingIn('alpha')]);
    }

    protected function setUp(): void
    {
        $this->rig = new LandingRig(self::getContainer());
        $this->first = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $this->second = DriverManager::getConnection($this->first->getParams());
        $platform = $this->second->getDatabasePlatform();
        $this->second->executeStatement(match (true) {
            $platform instanceof SQLitePlatform => 'PRAGMA busy_timeout = 100',
            $platform instanceof PostgreSQLPlatform => "SET lock_timeout = '100ms'",
            $platform instanceof AbstractMySQLPlatform => 'SET SESSION innodb_lock_wait_timeout = 1',
            default => 'SELECT 1',
        });
    }

    protected function tearDown(): void
    {
        $this->second->close();
        parent::tearDown();
    }

    private function secondWorker(): HandReadyHead
    {
        return new HandReadyHead($this->secondSlots(), $this->secondTurns(), $this->rig->clock);
    }

    // A driver error, or the landing queue's LandingNotChanged that wraps it, is the competitor's lock wait running out, because the forced order leaves it no other reason to fail; a real failure fails again in the run after the commit.
    private function beforeTheFirstWorkerCommits(Closure $firstWorker, Closure $competitor): void
    {
        $waited = false;
        $this->first->transactional(static function () use ($firstWorker, $competitor, &$waited): void {
            $firstWorker();

            try {
                $competitor();
            } catch (DriverException|LandingNotChanged) {
                $waited = true;
            }
        });

        if ($waited) {
            $competitor();
        }
    }

    private function secondLanding(): LandHandler
    {
        return new LandHandler($this->secondSlots(), $this->secondTurns(), new LandingJobLocks($this->rig->lockFactory), $this->rig->clock);
    }

    private function secondSlots(): LandingSlots
    {
        return new LandingSlots($this->second);
    }

    // A stub ledger, because the real one writes on the first connection, which would put the second worker's lines into the first worker's transaction; these cases read only the slot.
    private function secondTurns(): LandingTurns
    {
        $ledger = self::createStub(Ledger::class);
        $ledger->method('append')->willReturn(AppendResult::appended(Uuid::v7()));

        return new LandingTurns($this->secondSlots(), $ledger, $this->rig, $this->rig->clock);
    }
}
