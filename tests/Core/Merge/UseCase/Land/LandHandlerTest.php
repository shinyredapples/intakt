<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge\UseCase\Land;

use Intakt\Core\Merge\Contract\LandingRelease;
use Intakt\Core\Merge\Domain\ChangeHead;
use Intakt\Core\Merge\Domain\LandingSlot;
use Intakt\Core\Merge\Domain\ReadyHead;
use Intakt\Core\Merge\Infrastructure\LandingJobBusy;
use Intakt\Core\Merge\Infrastructure\LandingJobLocks;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Core\Merge\Infrastructure\LandingTurns;
use Intakt\Core\Merge\UseCase\HandReadyHead\HandReadyHead;
use Intakt\Core\Merge\UseCase\Land\Land;
use Intakt\Core\Merge\UseCase\Land\LandHandler;
use Intakt\Tests\Core\Merge\LandingRig;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

#[Group('persistence')]
#[CoversClass(LandHandler::class)]
#[CoversClass(LandingJobLocks::class)]
#[CoversClass(LandingJobBusy::class)]
#[UsesClass(HandReadyHead::class)]
#[UsesClass(LandingTurns::class)]
#[UsesClass(LandingSlots::class)]
#[UsesClass(Land::class)]
#[UsesClass(LandingSlot::class)]
#[UsesClass(ChangeHead::class)]
#[UsesClass(ReadyHead::class)]
#[UsesClass(LandingRelease::class)]
final class LandHandlerTest extends KernelTestCase
{
    private const string FIRST = '1111111111111111111111111111111111111111';
    private const string SECOND = '2222222222222222222222222222222222222222';

    private LandingRig $rig;

    // The reference case of test_lanes.py: a job that published and was then handed out again (its worker killed before the acknowledgement) must not publish twice.
    public function testALandingJobHandedOutAgainAfterItLandedRecordsTheHandOffOnce(): void
    {
        $this->rig->hand('alpha', '7', self::FIRST);
        $job = new Land('alpha', '7', self::FIRST, 1);
        $this->rig->land()($job);

        $this->rig->land()($job);

        self::assertSame(['landing_slot_taken alpha 7', 'landing_handed_off alpha 7', 'landing_slot_released alpha 7 merged'], $this->rig->lines());
    }

    // A worker killed after it noted the start and before it landed, its job handed out again within the same second: MySQL counts only changed rows, so the second note changes none.
    public function testALandingJobHandedOutAgainInTheSecondItStartedStillLands(): void
    {
        $this->rig->hand('alpha', '7', self::FIRST);
        $this->rig->slots()->markJobStarted('alpha', 1, $this->rig->clock->now());

        $this->rig->land()(new Land('alpha', '7', self::FIRST, 1));

        self::assertSame(['landing_slot_taken alpha 7', 'landing_handed_off alpha 7', 'landing_slot_released alpha 7 merged'], $this->rig->lines());
    }

    public function testALandingJobHandedOutAgainAfterTheNextHeadTookTheSlotLeavesThatHeadHoldingIt(): void
    {
        $this->rig->hand('alpha', '7', self::FIRST);
        $this->rig->hand('alpha', '8', self::SECOND);
        $job = new Land('alpha', '7', self::FIRST, 1);
        $this->rig->land()($job);

        $this->rig->land()($job);

        self::assertSame('8', $this->rig->holderOf('alpha'));
        self::assertSame(['landing_slot_taken alpha 7', 'landing_handed_off alpha 7', 'landing_slot_released alpha 7 merged', 'landing_slot_taken alpha 8'], $this->rig->lines());
    }

    public function testALandingJobOfAHeadAPushReplacedRecordsNothing(): void
    {
        $this->rig->hand('alpha', '7', self::FIRST);
        $this->rig->hand('alpha', '7', self::SECOND);

        $this->rig->land()(new Land('alpha', '7', self::FIRST, 1));

        self::assertSame(['landing_slot_taken alpha 7', 'landing_slot_released alpha 7 no_longer_ready', 'landing_slot_taken alpha 7'], $this->rig->lines());
    }

    // An order a busy queue can deliver in: the take's turn, not its head, must decide, because the same head took the slot again after its wait ceiling while its first job still waited.
    public function testALandingJobOfAnEarlierTakeOfTheSameHeadLeavesTheLaterTakeHoldingTheSlot(): void
    {
        $this->rig->hand('alpha', '7', self::FIRST);
        $this->rig->clock->sleep(20 * 60);
        $this->rig->check()();
        $this->rig->hand('alpha', '7', self::FIRST);

        $this->rig->land()(new Land('alpha', '7', self::FIRST, 1));

        self::assertSame(['7', 2], [$this->rig->holderOf('alpha'), $this->rig->slots()->holderOf('alpha')?->turn]);
        self::assertSame(['landing_slot_taken alpha 7', 'landing_slot_released alpha 7 wait_ceiling', 'landing_slot_taken alpha 7'], $this->rig->lines());
    }

    public function testTheLandingJobOfTheLaterTakeLandsIt(): void
    {
        $this->rig->hand('alpha', '7', self::FIRST);
        $this->rig->clock->sleep(20 * 60);
        $this->rig->check()();
        $this->rig->hand('alpha', '7', self::FIRST);

        $this->rig->land()(new Land('alpha', '7', self::FIRST, 2));

        self::assertSame([null, 'landing_slot_released alpha 7 merged'], [$this->rig->holderOf('alpha'), array_last($this->rig->lines())]);
    }

    public function testALandingJobWhileAnotherJobOfTheProjectRunsIsRetriedLater(): void
    {
        $this->rig->hand('alpha', '7', self::FIRST);
        $running = new LandingJobLocks($this->rig->lockFactory)->acquireFor('alpha');

        try {
            $this->expectException(LandingJobBusy::class);
            $this->rig->land()(new Land('alpha', '7', self::FIRST, 1));
        } finally {
            $running->release();
        }
    }

    public function testALandingJobGivesItsProjectsLockBackWhenItEnds(): void
    {
        $this->rig->hand('alpha', '7', self::FIRST);

        $this->rig->land()(new Land('alpha', '7', self::FIRST, 1));

        self::assertTrue(new LandingJobLocks($this->rig->lockFactory)->lockOf('alpha')->acquire());
    }

    protected function setUp(): void
    {
        $this->rig = new LandingRig(self::getContainer());
    }
}
