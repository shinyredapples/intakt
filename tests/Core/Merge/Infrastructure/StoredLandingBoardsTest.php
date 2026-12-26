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
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Tests\Core\Merge\LandingRig;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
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
    private LandingRig $rig;

    public function testTheBoardShowsTheHolderWithItsReadyTimeAndTheWaitingHeadsOldestFirst(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->clock->sleep(60);
        $this->rig->hand('alpha', '9', LandingRig::THIRD);
        $this->rig->clock->sleep(60);
        $this->rig->hand('alpha', '8', LandingRig::SECOND);

        $board = $this->rig->boards()->of('alpha');

        self::assertSame(
            ['7', '10:00:00', '10:00:00', ['9', '8']],
            [$board->holder?->change->value, $board->holder?->readyAt->format('H:i:s'), $board->holder?->holdsSlotSince?->format('H:i:s'), array_map(static fn (LandingHead $head): string => $head->change->value, $board->waiting)],
        );
    }

    public function testTheBoardListsAWaitingBlockerBeforeTheHeadsThatWereReadyFirst(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->hand('alpha', '8', LandingRig::SECOND);
        $this->rig->clock->sleep(60);
        $this->rig->hand('alpha', '9', LandingRig::THIRD);
        $this->rig->markBlocker('alpha', '9', LandingRig::THIRD);

        $board = $this->rig->boards()->of('alpha');

        self::assertSame(['7', ['9', '8']], [$board->holder?->change->value, array_map(static fn (LandingHead $head): string => $head->change->value, $board->waiting)]);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function listedCommits(): iterable
    {
        yield 'the merge of the holder' => ['7', LandingRig::THIRD, LandingRig::FIRST];
        yield 'the approved head itself' => ['7', LandingRig::FIRST, LandingRig::FIRST];
        yield 'another commit of the holder' => ['7', LandingRig::SECOND, LandingRig::SECOND];
        yield 'the same commit on another change' => ['8', LandingRig::THIRD, LandingRig::THIRD];
    }

    #[DataProvider('listedCommits')]
    public function testOnlyTheHoldersRecordedMergeStandsForItsApprovedHead(string $change, string $listed, string $reviewed): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        self::assertTrue($this->rig->slots()->keepPreparedMerge('alpha', 1, LandingRig::THIRD));

        self::assertSame($reviewed, $this->rig->boards()->of('alpha')->reviewedHeadOf(new ChangeId($change), new CommitId($listed))->hash);
    }

    public function testAMergeAnOlderReleaseLeftBehindStandsForNoHead(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        self::assertTrue($this->rig->slots()->keepPreparedMerge('alpha', 1, LandingRig::THIRD));
        $this->rig->connection()->executeStatement('UPDATE landing_slot SET turn = turn + 1');

        self::assertSame(LandingRig::THIRD, $this->rig->boards()->of('alpha')->reviewedHeadOf(new ChangeId('7'), new CommitId(LandingRig::THIRD))->hash);
    }

    public function testAProjectWhoseSlotWasNeverUsedHasAnEmptyBoard(): void
    {
        self::assertEquals(LandingBoard::empty(), $this->rig->boards()->of('alpha'));
    }

    public function testAProjectWhoseLastHeadLandedHasAnEmptyBoard(): void
    {
        $this->rig->hand('alpha', '7', LandingRig::FIRST);
        $this->rig->queue()->release('alpha', new ChangeId('7'), LandingRelease::Merged);

        self::assertEquals(LandingBoard::empty(), $this->rig->boards()->of('alpha'));
    }

    protected function setUp(): void
    {
        $this->rig = new LandingRig(self::getContainer());
    }
}
