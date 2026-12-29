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
use Intakt\Core\Merge\UseCase\Land\MergedHead;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Tests\Core\Merge\LandingRig;
use Intakt\Tests\Core\Merge\LockStoreWithAnInterlude;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Uid\Uuid;

// A second connection acts just before commit, so a test sees the other worker's order; it retries after commit if its lock wait expires.
#[Group('persistence')]
#[CoversClass(LandingSlots::class)]
#[CoversClass(LandingTurns::class)]
#[UsesClass(HandReadyHead::class)]
#[UsesClass(LandHandler::class)]
#[UsesClass(MergedHead::class)]
#[UsesClass(LandingJobLocks::class)]
#[UsesClass(Land::class)]
#[UsesClass(LandingSlot::class)]
#[UsesClass(ChangeHead::class)]
#[UsesClass(ReadyHead::class)]
#[UsesClass(LandingRelease::class)]
#[UsesClass(LandingNotChanged::class)]
final class LandingTurnsInterleavingTest extends KernelTestCase
{
    private LandingRig $rig;

    private Connection $first;

    private Connection $second;

    public function testAHeadHandedOffWhileTheHolderGivesTheSlotBackTakesTheFreedSlot(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);

        $this->beforeTheFirstWorkerCommits(
            fn () => $this->rig->hand('alpha', '8', LandingRig::SECOND),
            fn (): bool => $this->secondWorker()->release('alpha', new ChangeId('7'), LandingRelease::NoLongerReady),
        );

        self::assertSame(['8', []], [$this->rig->holderOf('alpha'), $this->rig->waitingIn('alpha')]);
    }

    public function testAWaitingHeadThatStopsBeingReadyWhileTheHolderLandsIsNotPromoted(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->hand('alpha', '8', LandingRig::SECOND);

        $this->beforeTheFirstWorkerCommits(
            fn (): bool => $this->rig->queue()->release('alpha', new ChangeId('8'), LandingRelease::NoLongerReady),
            fn () => $this->secondLanding()(new Land('alpha', '7', LandingRig::FIRST, 1)),
        );

        self::assertSame([null, []], [$this->rig->holderOf('alpha'), $this->rig->waitingIn('alpha')]);
    }

    // The release has asked for the lock of the push but not committed when the job takes it, so only the slot's row lock can still stop the push.
    public function testAReleaseThatHasNotCommittedYetHoldsBackThePushOfTheMerge(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->slots()->keepPreparedMerge('alpha', 1, LandingRig::THIRD);
        $this->rig->slots()->keepContentBeforePush('alpha', 1, $this->rig->world->pullContent);
        $releasing = new LockStoreWithAnInterlude(function (): void {
            $this->first->beginTransaction();
            $this->rig->queue()->release('alpha', new ChangeId('7'), LandingRelease::NoLongerReady);
        });

        try {
            $this->rig->mergedHead($this->secondSlots(), new LockFactory($releasing))->outcomeOf(new Land('alpha', '7', LandingRig::FIRST, 1), $this->rig->clock->now(), LandingRig::THIRD);
            self::fail('The push must wait for the release.');
        } catch (DriverException) {
            $this->first->commit();
        }

        self::assertSame([0, null], [$this->rig->world->publications, $this->rig->holderOf('alpha')]);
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

    // Ignored here, because a real driver error would recur when the competitor retries after commit.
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
        return $this->rig->landOn($this->second, $this->secondTurns());
    }

    private function secondSlots(): LandingSlots
    {
        return new LandingSlots($this->second);
    }

    // Use a stub to keep the second worker's ledger writes out of the first transaction. Only the slot matters here.
    private function secondTurns(): LandingTurns
    {
        $ledger = self::createStub(Ledger::class);
        $ledger->method('append')->willReturn(AppendResult::appended(Uuid::v7()));
        // The real read, because a settling turn looks up the reviewed head and a stub cannot make up a list of recorded events.
        $ledger->method('readOfKindsMentioning')->willReturnCallback($this->rig->ledger->readOfKindsMentioning(...));

        return new LandingTurns($this->secondSlots(), $this->rig->order(), $ledger, $this->rig, $this->rig->clock, new LandingJobLocks($this->rig->lockFactory));
    }
}
