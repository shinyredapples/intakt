<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge\UseCase\CheckLandingSlots;

use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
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
use Intakt\Core\Platform\Contract\SchedulesAcrossRestarts;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Tests\Core\Merge\LandingRig;
use Intakt\Tests\Core\Merge\LockStoreWithAnInterlude;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Messenger\Exception\TransportException;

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
#[UsesClass(SchedulesAcrossRestarts::class)]
final class CheckLandingSlotsHandlerTest extends KernelTestCase
{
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

    // A new turn of the same head must survive a check of the dead job.
    public function testACheckThatReadAnEarlierTakeOfTheSameHeadLeavesTheLaterTakeHoldingTheSlot(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->slots()->markJobStarted('alpha', 1, $this->rig->clock->now());
        $takenAgain = new LockStoreWithAnInterlude(function (): void {
            $this->rig->queue()->release('alpha', new ChangeId('7'), LandingRelease::NoLongerReady);
            $this->rig->hand('alpha', '7', LandingRig::FIRST);
        });

        $this->rig->check(locks: new LockFactory($takenAgain))();

        self::assertSame(['7', 2], [$this->rig->holderOf('alpha'), $this->rig->slots()->holderOf('alpha')?->turn]);
        self::assertNotContains('landing_slot_released alpha 7 job_died', $this->rig->lines());
    }

    // The job ends after the check read its start mark, so the free lock no longer means a dead job.
    public function testAJobThatWaitsForItsMergedHeadAfterTheCheckReadItsStartKeepsTheTurn(): void
    {
        $this->twoHeadsReady();
        $this->rig->slots()->markJobStarted('alpha', 1, $this->rig->clock->now());
        $prepared = new LockStoreWithAnInterlude(function (): void {
            $this->rig->slots()->keepPreparedMerge('alpha', 1, str_repeat('c', 40));
            $this->rig->slots()->markJobWaiting('alpha', 1);
        });

        $this->rig->check(locks: new LockFactory($prepared))();

        self::assertSame(['7', 1, str_repeat('c', 40)], [$this->rig->holderOf('alpha'), $this->rig->slots()->holderOf('alpha')?->turn, $this->rig->slots()->holderOf('alpha')?->merged]);
        self::assertNotContains('landing_slot_released alpha 7 job_died', $this->rig->lines());
    }

    public function testAFailedReleaseInOneProjectIsLoggedAndTheNextProjectStillGetsItsSlotBack(): void
    {
        $this->twoHeadsReady();
        $this->rig->hand('beta', '3', LandingRig::FIRST);
        $this->rig->hand('beta', '4', LandingRig::SECOND);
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

    public function testAPromotionRefusedAfterTheReleaseWasAppendedLetsTheNextProjectRecoverAndTheRetryLand(): void
    {
        $this->bothProjectsAtTheirCeiling();
        $ledger = self::createStub(Ledger::class);
        $ledger->method('append')->willReturnCallback(fn (LedgerEvent $event): AppendResult => 'alpha' === $event->subject && LedgerEventKind::LandingSlotTaken === $event->kind ? AppendResult::failed('the ledger is full') : $this->rig->ledger->append($event));
        $this->rig->check($ledger, $this->loggerExpectingAFailureOfAlpha(LandingNotRecorded::class))();

        $this->assertBetaRecoveredAndAlphaLandsOnRetry();
    }

    public function testAJobEnqueueRefusedAfterThePromotionWasAppendedLetsTheNextProjectRecoverAndTheRetryLand(): void
    {
        $this->bothProjectsAtTheirCeiling();
        $this->rig->refusingJobsOf = 'alpha';

        $this->rig->check(null, $this->loggerExpectingAFailureOfAlpha(TransportException::class))();

        $this->rig->refusingJobsOf = null;
        $this->assertBetaRecoveredAndAlphaLandsOnRetry();
    }

    public function testALockStoreFailureInOneProjectIsLoggedAndTheNextProjectStillGetsItsSlotBack(): void
    {
        $this->rig->hand('beta', '3', LandingRig::FIRST);
        $this->rig->hand('beta', '4', LandingRig::SECOND);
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
        self::assertCount(1, new LandingSchedule(new SchedulesAcrossRestarts(new ArrayAdapter()))->getSchedule()->getRecurringMessages());
    }

    protected function setUp(): void
    {
        $this->rig = new LandingRig(self::getContainer());
    }

    private function twoHeadsReady(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->hand('alpha', '8', LandingRig::SECOND);
    }

    // Alpha is checked first, so its failure comes after its release was appended and before beta's release takes the freed ledger position.
    private function bothProjectsAtTheirCeiling(): void
    {
        $this->twoHeadsReady();
        $this->rig->hand('beta', '7', LandingRig::FIRST);
        $this->rig->hand('beta', '8', LandingRig::SECOND);
        $this->rig->clock->sleep(20 * 60);
        $this->rig->queued = [];
    }

    /**
     * @param class-string $failure
     */
    private function loggerExpectingAFailureOfAlpha(string $failure): LoggerInterface
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            'Could not check a project\'s landing slot.',
            self::callback(static fn (array $context): bool => 'alpha' === $context['project'] && '7' === $context['change'] && $context['exception'] instanceof $failure),
        );

        return $logger;
    }

    private function assertBetaRecoveredAndAlphaLandsOnRetry(): void
    {
        $before = ['landing_slot_taken alpha 7', 'landing_slot_taken beta 7'];
        self::assertSame(['7', '8'], [$this->rig->holderOf('alpha'), $this->rig->holderOf('beta')]);
        self::assertSame([...$before, 'landing_slot_released beta 7 wait_ceiling', 'landing_slot_taken beta 8'], $this->rig->lines());
        self::assertSame(['beta 8'], $this->queuedJobs());

        $this->rig->check()();

        self::assertSame(['8', '8'], [$this->rig->holderOf('alpha'), $this->rig->holderOf('beta')]);
        self::assertSame([...$before, 'landing_slot_released beta 7 wait_ceiling', 'landing_slot_taken beta 8', 'landing_slot_released alpha 7 wait_ceiling', 'landing_slot_taken alpha 8'], $this->rig->lines());
        self::assertSame(['beta 8', 'alpha 8'], $this->queuedJobs());
    }

    /**
     * @return list<string>
     */
    private function queuedJobs(): array
    {
        return array_map(static fn (Land $job): string => $job->project.' '.$job->change, $this->rig->queued);
    }
}
