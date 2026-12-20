<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge\UseCase\CheckLandingSlots;

use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Merge\Contract\LandingRelease;
use Intakt\Core\Merge\Domain\ChangeHead;
use Intakt\Core\Merge\Domain\LandingSlot;
use Intakt\Core\Merge\Domain\ReadyHead;
use Intakt\Core\Merge\Infrastructure\LandingJobLocks;
use Intakt\Core\Merge\Infrastructure\LandingNotRecorded;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Core\Merge\Infrastructure\LandingTurns;
use Intakt\Core\Merge\UseCase\CheckLandingSlots\CheckLandingSlots;
use Intakt\Core\Merge\UseCase\CheckLandingSlots\CheckLandingSlotsHandler;
use Intakt\Core\Merge\UseCase\CheckLandingSlots\LandingSchedule;
use Intakt\Core\Merge\UseCase\HandReadyHead\HandReadyHead;
use Intakt\Core\Merge\UseCase\Land\Land;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Tests\Core\Merge\LandingRig;
use Intakt\Tests\Core\Merge\LockStoreWithAnInterlude;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;

#[Group('persistence')]
#[CoversClass(CheckLandingSlotsHandler::class)]
#[CoversClass(LandingSchedule::class)]
#[UsesClass(CheckLandingSlots::class)]
#[UsesClass(HandReadyHead::class)]
#[UsesClass(LandingTurns::class)]
#[UsesClass(LandingSlots::class)]
#[UsesClass(LandingJobLocks::class)]
#[UsesClass(Land::class)]
#[UsesClass(LandingSlot::class)]
#[UsesClass(ChangeHead::class)]
#[UsesClass(ReadyHead::class)]
#[UsesClass(LandingRelease::class)]
#[UsesClass(LandingNotRecorded::class)]
final class CheckLandingSlotsHandlerTest extends KernelTestCase
{
    private const string FIRST = '1111111111111111111111111111111111111111';
    private const string SECOND = '2222222222222222222222222222222222222222';

    private LandingRig $rig;

    public function testAHolderAtItsWaitCeilingGivesTheSlotToTheNextHead(): void
    {
        $this->twoHeadsReady();
        $this->rig->clock->sleep(20 * 60);

        $this->rig->check()();

        self::assertSame('8', $this->rig->holderOf('alpha'));
        self::assertSame('landing_slot_released alpha 7 wait_ceiling', $this->rig->lines()[1]);
    }

    public function testAHolderASecondBeforeItsWaitCeilingKeepsTheSlot(): void
    {
        $this->twoHeadsReady();
        $this->rig->clock->sleep(20 * 60 - 1);

        $this->rig->check()();

        self::assertSame('7', $this->rig->holderOf('alpha'));
    }

    // The check read the holder whose job died; before it releases, the holder gives the slot back and its head takes it again with a new landing job that has not started: the check must leave that take alone.
    public function testACheckThatReadAnEarlierTakeOfTheSameHeadLeavesTheLaterTakeHoldingTheSlot(): void
    {
        $this->rig->hand('alpha', '7', self::FIRST);
        $this->rig->slots()->markJobStarted('alpha', 1, $this->rig->clock->now());
        $takenAgain = new LockStoreWithAnInterlude(function (): void {
            $this->rig->queue()->release('alpha', new ChangeId('7'), LandingRelease::NoLongerReady);
            $this->rig->hand('alpha', '7', self::FIRST);
        });

        $this->rig->check(locks: new LockFactory($takenAgain))();

        self::assertSame(['7', 2], [$this->rig->holderOf('alpha'), $this->rig->slots()->holderOf('alpha')?->turn]);
        self::assertNotContains('landing_slot_released alpha 7 job_died', $this->rig->lines());
    }

    public function testAFailedReleaseInOneProjectIsLoggedAndTheNextProjectStillGetsItsSlotBack(): void
    {
        $this->twoHeadsReady();
        $this->rig->hand('beta', '3', self::FIRST);
        $this->rig->hand('beta', '4', self::SECOND);
        $this->rig->clock->sleep(20 * 60);
        $ledger = self::createStub(Ledger::class);
        $ledger->method('append')->willReturnCallback(fn (LedgerEvent $event): AppendResult => 'alpha' === $event->subject ? AppendResult::failed('the ledger is full') : $this->rig->ledger->append($event));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            'Could not check a project\'s landing slot.',
            self::callback(static fn (array $context): bool => 'alpha' === $context['project'] && '7' === $context['change'] && $context['exception'] instanceof LandingNotRecorded),
        );

        $this->rig->check($ledger, $logger)();

        self::assertSame(['7', '4'], [$this->rig->holderOf('alpha'), $this->rig->holderOf('beta')]);
    }

    public function testALockStoreFailureInOneProjectIsLoggedAndTheNextProjectStillGetsItsSlotBack(): void
    {
        $this->rig->hand('beta', '3', self::FIRST);
        $this->rig->hand('beta', '4', self::SECOND);
        $this->rig->clock->sleep(20 * 60);
        $this->twoHeadsReady();
        $this->rig->slots()->markJobStarted('alpha', 1, $this->rig->clock->now());
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            'Could not check a project\'s landing slot.',
            self::callback(static fn (array $context): bool => 'alpha' === $context['project'] && $context['exception'] instanceof LockAcquiringException),
        );

        $store = self::createStub(PersistingStoreInterface::class);
        $store->method('save')->willThrowException(new LockAcquiringException('the lock store is out of reach'));

        $this->rig->check(null, $logger, new LockFactory($store))();

        self::assertSame(['7', '4'], [$this->rig->holderOf('alpha'), $this->rig->holderOf('beta')]);
    }

    public function testAHolderWhoseStartedJobDiedGivesTheSlotToTheNextHead(): void
    {
        $this->twoHeadsReady();
        $this->rig->slots()->markJobStarted('alpha', 1, $this->rig->clock->now());

        $this->rig->check()();

        self::assertSame('8', $this->rig->holderOf('alpha'));
        self::assertSame('landing_slot_released alpha 7 job_died', $this->rig->lines()[1]);
    }

    public function testAHolderWhoseJobStillRunsKeepsTheSlot(): void
    {
        $this->twoHeadsReady();
        $this->rig->slots()->markJobStarted('alpha', 1, $this->rig->clock->now());
        $running = new LandingJobLocks($this->rig->lockFactory)->acquireFor('alpha');

        try {
            $this->rig->check()();
        } finally {
            $running->release();
        }

        self::assertSame('7', $this->rig->holderOf('alpha'));
    }

    public function testAHolderWhoseJobHasNotStartedYetKeepsTheSlot(): void
    {
        $this->twoHeadsReady();

        $this->rig->check()();

        self::assertSame('7', $this->rig->holderOf('alpha'));
    }

    public function testTheCheckRunsEveryMinute(): void
    {
        self::assertSame('1 minute', LandingSchedule::INTERVAL);
        self::assertCount(1, new LandingSchedule()->getSchedule()->getRecurringMessages());
    }

    protected function setUp(): void
    {
        $this->rig = new LandingRig(self::getContainer());
    }

    private function twoHeadsReady(): void
    {
        $this->rig->hand('alpha', '7', self::FIRST);
        $this->rig->hand('alpha', '8', self::SECOND);
    }
}
