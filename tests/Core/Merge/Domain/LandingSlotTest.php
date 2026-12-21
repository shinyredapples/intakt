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
     * @return iterable<string, array{string, ?string, int, bool}>
     */
    public static function candidates(): iterable
    {
        yield 'the merge of this turn' => ['7', self::MERGED, 2, true];
        yield 'the approved head itself' => ['7', self::HEAD, 2, false];
        yield 'the merge named for another change' => ['8', self::MERGED, 2, false];
        yield 'no listed commit' => ['7', null, 2, false];
        yield 'the merge of an earlier turn' => ['7', self::MERGED, 1, false];
    }

    #[DataProvider('candidates')]
    public function testOnlyTheExactMergeTheHoldersCurrentTurnRecordedIsItsPreparedMerge(string $change, ?string $commit, int $mergedTurn, bool $prepared): void
    {
        $slot = new LandingSlot(
            'alpha',
            '7',
            self::HEAD,
            turn: 2,
            merged: self::MERGED,
            mergedTurn: $mergedTurn,
        );

        self::assertSame($prepared, $slot->isPreparedMerge($change, $commit));
    }

    public function testAMergeOfAnEarlierTurnIsNoMergeOfThisTurn(): void
    {
        self::assertSame([null, self::MERGED], [
            new LandingSlot(
                'alpha',
                '7',
                self::HEAD,
                turn: 2,
                merged: self::MERGED,
                mergedTurn: 1,
            )->mergeOfThisTurn(),
            new LandingSlot(
                'alpha',
                '7',
                self::HEAD,
                turn: 2,
                merged: self::MERGED,
                mergedTurn: 2,
            )->mergeOfThisTurn(),
        ]);
    }
}
