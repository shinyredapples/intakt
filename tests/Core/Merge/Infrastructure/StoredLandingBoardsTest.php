<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge\Infrastructure;

use Intakt\Core\Merge\Contract\LandingBoard;
use Intakt\Core\Merge\Contract\LandingHead;
use Intakt\Core\Merge\Contract\LandingRelease;
use Intakt\Core\Merge\Domain\ChangeHead;
use Intakt\Core\Merge\Domain\LandingSlot;
use Intakt\Core\Merge\Domain\ReadyHead;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Core\Merge\Infrastructure\LandingTurns;
use Intakt\Core\Merge\Infrastructure\StoredLandingBoards;
use Intakt\Core\Merge\UseCase\HandReadyHead\HandReadyHead;
use Intakt\Core\Merge\UseCase\Land\Land;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Tests\Core\Merge\LandingRig;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

#[Group('persistence')]
#[CoversClass(StoredLandingBoards::class)]
#[CoversClass(LandingSlots::class)]
#[CoversClass(LandingBoard::class)]
#[UsesClass(LandingHead::class)]
#[UsesClass(HandReadyHead::class)]
#[UsesClass(LandingTurns::class)]
#[UsesClass(Land::class)]
#[UsesClass(LandingSlot::class)]
#[UsesClass(ChangeHead::class)]
#[UsesClass(ReadyHead::class)]
#[UsesClass(LandingRelease::class)]
final class StoredLandingBoardsTest extends KernelTestCase
{
    private const string FIRST = '1111111111111111111111111111111111111111';
    private const string SECOND = '2222222222222222222222222222222222222222';
    private const string THIRD = '3333333333333333333333333333333333333333';

    private LandingRig $rig;

    public function testTheBoardShowsTheHolderWithItsReadyTimeAndTheWaitingHeadsOldestFirst(): void
    {
        $this->rig->hand('alpha', '7', self::FIRST);
        $this->rig->clock->sleep(60);
        $this->rig->hand('alpha', '9', self::THIRD);
        $this->rig->clock->sleep(60);
        $this->rig->hand('alpha', '8', self::SECOND);

        $board = $this->rig->boards()->of('alpha');

        self::assertSame(
            ['7', '10:00:00', '10:00:00', ['9', '8']],
            [$board->holder?->change->value, $board->holder?->readyAt->format('H:i:s'), $board->holder?->holdsSlotSince?->format('H:i:s'), array_map(static fn (LandingHead $head): string => $head->change->value, $board->waiting)],
        );
    }

    public function testAProjectWhoseSlotWasNeverUsedHasAnEmptyBoard(): void
    {
        self::assertEquals(LandingBoard::empty(), $this->rig->boards()->of('alpha'));
    }

    public function testAProjectWhoseLastHeadLandedHasAnEmptyBoard(): void
    {
        $this->rig->hand('alpha', '7', self::FIRST);
        $this->rig->queue()->release('alpha', new ChangeId('7'), LandingRelease::Merged);

        self::assertEquals(LandingBoard::empty(), $this->rig->boards()->of('alpha'));
    }

    protected function setUp(): void
    {
        $this->rig = new LandingRig(self::getContainer());
    }
}
