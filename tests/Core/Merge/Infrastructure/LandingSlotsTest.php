<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge\Infrastructure;

use Intakt\Core\Merge\Contract\LandingRelease;
use Intakt\Core\Merge\Domain\ChangeHead;
use Intakt\Core\Merge\Domain\LandingSlot;
use Intakt\Core\Merge\Domain\ReadyHead;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Core\Merge\Infrastructure\LandingTurns;
use Intakt\Core\Merge\UseCase\HandReadyHead\HandReadyHead;
use Intakt\Core\Merge\UseCase\Land\Land;
use Intakt\Tests\Core\Merge\LandingRig;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

#[Group('persistence')]
#[CoversClass(LandingSlots::class)]
#[CoversClass(LandingTurns::class)]
#[UsesClass(HandReadyHead::class)]
#[UsesClass(Land::class)]
#[UsesClass(LandingSlot::class)]
#[UsesClass(ChangeHead::class)]
#[UsesClass(ReadyHead::class)]
#[UsesClass(LandingRelease::class)]
final class LandingSlotsTest extends KernelTestCase
{
    private const string FIRST = '1111111111111111111111111111111111111111';
    private const string SECOND = '2222222222222222222222222222222222222222';
    private const string THIRD = '3333333333333333333333333333333333333333';

    private LandingRig $rig;

    // Forced order: both workers read the free slot before either writes, so only the conditional update decides.
    public function testTwoTakesThatBothReadAFreeSlotGiveItToExactlyOneHead(): void
    {
        $slots = $this->rig->slots();
        $slots->open('alpha');
        $first = new ReadyHead('alpha', '7', self::FIRST, $this->rig->clock->now());
        $second = new ReadyHead('alpha', '8', self::SECOND, $this->rig->clock->now());
        $bothSawItFree = !$slots->holderOf('alpha') instanceof LandingSlot;

        $taken = [$slots->take($first, $this->rig->clock->now()), $slots->take($second, $this->rig->clock->now())];

        self::assertSame([true, [1, null], '7'], [$bothSawItFree, $taken, $this->rig->holderOf('alpha')]);
    }

    public function testEachTakeOfTheSlotHasATurnNoEarlierTakeHad(): void
    {
        $slots = $this->rig->slots();
        $slots->open('alpha');
        $ready = new ReadyHead('alpha', '7', self::FIRST, $this->rig->clock->now());

        $turns = [$slots->take($ready, $this->rig->clock->now()), $slots->freeTurn('alpha', 1), $slots->take($ready, $this->rig->clock->now())];

        self::assertSame([1, true, 2], $turns);
    }

    public function testFreeingAnEarlierTurnLeavesTheLaterTakeOfTheSameHeadHoldingTheSlot(): void
    {
        $slots = $this->rig->slots();
        $slots->open('alpha');
        $ready = new ReadyHead('alpha', '7', self::FIRST, $this->rig->clock->now());
        $slots->take($ready, $this->rig->clock->now());
        $slots->freeTurn('alpha', 1);
        $slots->take($ready, $this->rig->clock->now());

        self::assertSame([false, false, '7'], [$slots->freeTurn('alpha', 1), $slots->markJobStarted('alpha', 1, $this->rig->clock->now()), $this->rig->holderOf('alpha')]);
    }

    public function testAReleaseDeliveredAgainAfterTheSlotMovedOnLeavesTheNewHolderInPlace(): void
    {
        $this->rig->hand('alpha', '7', self::FIRST);
        $this->rig->hand('alpha', '8', self::SECOND);
        $this->rig->slots()->inTurnOf('alpha', fn (): bool => $this->rig->turns()->release(new ChangeHead('alpha', '7', self::FIRST), LandingRelease::JobDied));

        $again = $this->rig->slots()->inTurnOf('alpha', fn (): bool => $this->rig->turns()->release(new ChangeHead('alpha', '7', self::FIRST), LandingRelease::JobDied));

        self::assertSame([false, '8'], [$again, $this->rig->holderOf('alpha')]);
    }

    public function testAReleaseNamingAnOlderHeadOfTheHoldingChangeLeavesTheNewerHeadHoldingIt(): void
    {
        $this->rig->hand('alpha', '7', self::FIRST);
        $this->rig->hand('alpha', '7', self::THIRD);

        $released = $this->rig->slots()->inTurnOf('alpha', fn (): bool => $this->rig->turns()->release(new ChangeHead('alpha', '7', self::FIRST), LandingRelease::WaitCeiling));

        self::assertSame([false, self::THIRD], [$released, $this->rig->slots()->holderOf('alpha')?->head]);
    }

    public function testOpeningASlotTwiceKeepsOneFreeSlot(): void
    {
        $this->rig->slots()->open('alpha');
        $this->rig->slots()->open('alpha');

        self::assertNull($this->rig->slots()->holderOf('alpha'));
        self::assertSame([], $this->rig->slots()->held());
    }

    protected function setUp(): void
    {
        $this->rig = new LandingRig(self::getContainer());
    }
}
