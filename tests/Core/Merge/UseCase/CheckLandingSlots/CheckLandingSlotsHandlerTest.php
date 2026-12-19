<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge\UseCase\CheckLandingSlots;

use Intakt\Core\Merge\Contract\LandingRelease;
use Intakt\Core\Merge\Domain\ChangeHead;
use Intakt\Core\Merge\Domain\LandingSlot;
use Intakt\Core\Merge\Domain\ReadyHead;
use Intakt\Core\Merge\Infrastructure\LandingJobLocks;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Core\Merge\Infrastructure\LandingTurns;
use Intakt\Core\Merge\UseCase\CheckLandingSlots\CheckLandingSlots;
use Intakt\Core\Merge\UseCase\CheckLandingSlots\CheckLandingSlotsHandler;
use Intakt\Core\Merge\UseCase\CheckLandingSlots\LandingSchedule;
use Intakt\Core\Merge\UseCase\HandReadyHead\HandReadyHead;
use Intakt\Core\Merge\UseCase\Land\Land;
use Intakt\Tests\Core\Merge\LandingRig;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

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

    public function testAHolderWhoseStartedJobDiedGivesTheSlotToTheNextHead(): void
    {
        $this->twoHeadsReady();
        $this->rig->slots()->markJobStarted(new ChangeHead('alpha', '7', self::FIRST), $this->rig->clock->now());

        $this->rig->check()();

        self::assertSame('8', $this->rig->holderOf('alpha'));
        self::assertSame('landing_slot_released alpha 7 job_died', $this->rig->lines()[1]);
    }

    public function testAHolderWhoseJobStillRunsKeepsTheSlot(): void
    {
        $this->twoHeadsReady();
        $this->rig->slots()->markJobStarted(new ChangeHead('alpha', '7', self::FIRST), $this->rig->clock->now());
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
