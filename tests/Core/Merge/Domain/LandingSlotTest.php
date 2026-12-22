<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge\Domain;

use Intakt\Core\Merge\Domain\LandingSlot;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(LandingSlot::class)]
final class LandingSlotTest extends TestCase
{
    private const string HEAD = '1111111111111111111111111111111111111111';
    private const string MERGED = '4444444444444444444444444444444444444444';

    /**
     * @return iterable<string, array{string, ?string, bool}>
     */
    public static function candidates(): iterable
    {
        yield 'the merge of this turn' => ['7', self::MERGED, true];
        yield 'the approved head itself' => ['7', self::HEAD, false];
        yield 'the merge named for another change' => ['8', self::MERGED, false];
        yield 'no listed commit' => ['7', null, false];
    }

    #[DataProvider('candidates')]
    public function testOnlyTheExactMergeTheHoldersCurrentTurnRecordedIsItsPreparedMerge(string $change, ?string $commit, bool $prepared): void
    {
        self::assertSame($prepared, $this->slotWithMergeOfTurn(2)->isPreparedMerge($change, $commit));
    }

    public function testTheMergeOfAnEarlierTurnIsNeitherThisTurnsMergeNorItsPreparedMerge(): void
    {
        $slot = $this->slotWithMergeOfTurn(1);

        self::assertSame([null, false], [$slot->mergeOfThisTurn(), $slot->isPreparedMerge('7', self::MERGED)]);
    }

    public function testTheMergeOfThisTurnIsReadBack(): void
    {
        self::assertSame(self::MERGED, $this->slotWithMergeOfTurn(2)->mergeOfThisTurn());
    }

    // Turn 2 holds the slot, so a merge of turn 1 is one an older release left behind.
    private function slotWithMergeOfTurn(int $mergedTurn): LandingSlot
    {
        return new LandingSlot(
            'alpha',
            '7',
            self::HEAD,
            turn: 2,
            merged: self::MERGED,
            mergedTurn: $mergedTurn,
        );
    }
}
