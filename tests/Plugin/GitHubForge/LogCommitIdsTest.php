<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Generator;
use Intakt\Plugin\GitHubForge\Domain\LogCommitIds;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(LogCommitIds::class)]
final class LogCommitIdsTest extends TestCase
{
    private const int MOST = 100;

    private int $linesRead = 0;

    public function testEveryRunOfSevenOrMoreHexDigitsIsCollectedOnceInLowerCase(): void
    {
        self::assertSame(['1a2b3c4', '1a2b3c4d5e'], $this->idsIn(['HEAD is now at 1A2B3C4 Merge', 'fetch +1a2b3c4d5e:refs/remotes/pull/7/merge', 'again 1a2b3c4']));
    }

    public function testARunShorterThanSevenDigitsIsNoCommitId(): void
    {
        self::assertSame([], $this->idsIn(['added 12 packages in 1a2b3c, cafe beef']));
    }

    public function testARunGluedToLettersThatAreNoHexIsStillCollected(): void
    {
        self::assertSame(['1a2b3c4d'], $this->idsIn(['v1.0-3-g1a2b3c4d']));
    }

    public function testARunLongerThanAnyObjectFormatIsKeptWhole(): void
    {
        $run = str_repeat('ab', 40);

        self::assertSame([$run], $this->idsIn(['x '.$run.' y']));
    }

    public function testALogRepeatingOneIdOnEveryLineYieldsThatIdOnceWithoutCopyingTheListPerLine(): void
    {
        $started = hrtime(true);
        $ids = $this->idsIn(array_fill(0, 200_000, 'HEAD is now at 1a2b3c4 and 1a2b3c4'));

        self::assertSame(['1a2b3c4'], $ids);
        self::assertLessThan(5_000_000_000, hrtime(true) - $started);
    }

    public function testAnAllDigitIdStaysAString(): void
    {
        self::assertSame(['1234567', '7654321'], $this->idsIn(['1234567 7654321 1234567']));
    }

    public function testPrefixesOfTheKnownCommitsAreLeftOut(): void
    {
        $head = str_repeat('1', 39).'a';

        self::assertSame([$head.'b', '2222222'], $this->idsIn(['1111111', $head, $head.'b', '2222222'], $head, str_repeat('3', 40)));
    }

    public function testExactlyTheLimitOfDistinctIdsIsCollected(): void
    {
        self::assertCount(self::MOST, $this->idsIn([implode(' ', $this->distinctIds(self::MOST))]));
    }

    public function testOneDistinctIdOverTheLimitGivesNull(): void
    {
        self::assertNull(LogCommitIds::in([implode(' ', $this->distinctIds(self::MOST + 1))], self::MOST));
    }

    public function testCollectionStopsAtTheLineThatPassesTheLimit(): void
    {
        $named = LogCommitIds::in($this->countedLines($this->distinctIds(1_000)), self::MOST);

        self::assertNull($named);
        self::assertSame(self::MOST + 1, $this->linesRead);
    }

    public function testKnownPrefixesDoNotCountTowardsTheLimit(): void
    {
        $head = str_repeat('a', 40);
        $ids = $this->idsIn(array_merge(array_fill(0, 500, 'checkout '.substr($head, 0, 7)), $this->distinctIds(self::MOST)), $head);

        self::assertCount(self::MOST, $ids);
    }

    public function testOneLineHoldingManyDistinctIdsStopsAtTheLimit(): void
    {
        $line = implode(' ', $this->distinctIds(200_000));
        $started = hrtime(true);
        $named = LogCommitIds::in([$line], self::MOST);

        self::assertNull($named);
        self::assertLessThan(1_000_000_000, hrtime(true) - $started);
    }

    /**
     * @param list<string> $texts
     *
     * @return list<string>
     */
    private function idsIn(array $texts, string ...$known): array
    {
        $named = LogCommitIds::in($texts, self::MOST, ...$known);
        self::assertNotNull($named);

        return $named->ids;
    }

    /**
     * @return list<string>
     */
    private function distinctIds(int $count): array
    {
        return array_map(static fn (int $index): string => sprintf('%07x', 0x1000000 + $index), range(1, $count));
    }

    /**
     * @param list<string> $lines
     *
     * @return Generator<string>
     */
    private function countedLines(array $lines): Generator
    {
        foreach ($lines as $line) {
            ++$this->linesRead;
            yield $line;
        }
    }
}
