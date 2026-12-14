<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\GitHubForge\Domain\LogCommitIds;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(LogCommitIds::class)]
final class LogCommitIdsTest extends TestCase
{
    public function testEveryRunOfSevenOrMoreHexDigitsIsCollectedOnceInLowerCase(): void
    {
        $ids = LogCommitIds::in(['HEAD is now at 1A2B3C4 Merge', 'fetch +1a2b3c4d5e:refs/remotes/pull/7/merge', 'again 1a2b3c4']);

        self::assertSame(['1a2b3c4', '1a2b3c4d5e'], $ids->ids);
    }

    public function testARunShorterThanSevenDigitsIsNoCommitId(): void
    {
        self::assertSame([], LogCommitIds::in(['added 12 packages in 1a2b3c, cafe beef'])->ids);
    }

    public function testARunGluedToLettersThatAreNoHexIsStillCollected(): void
    {
        self::assertSame(['1a2b3c4d'], LogCommitIds::in(['v1.0-3-g1a2b3c4d'])->ids);
    }

    public function testARunLongerThanAnyObjectFormatIsKeptWhole(): void
    {
        $run = str_repeat('ab', 40);

        self::assertSame([$run], LogCommitIds::in(['x '.$run.' y'])->ids);
    }

    public function testALogRepeatingOneIdOnEveryLineYieldsThatIdOnceWithoutCopyingTheListPerLine(): void
    {
        $started = hrtime(true);
        $ids = LogCommitIds::in(array_fill(0, 200_000, 'HEAD is now at 1a2b3c4 and 1a2b3c4'));

        self::assertSame(['1a2b3c4'], $ids->ids);
        self::assertLessThan(5_000_000_000, hrtime(true) - $started);
    }

    public function testAnAllDigitIdStaysAString(): void
    {
        self::assertSame(['1234567', '7654321'], LogCommitIds::in(['1234567 7654321 1234567'])->ids);
    }

    public function testOutsideDropsOnlyPrefixesOfTheGivenCommits(): void
    {
        $head = str_repeat('1', 39).'a';
        $ids = LogCommitIds::in(['1111111', $head, $head.'b', '2222222'])->outside($head, str_repeat('3', 40));

        self::assertSame([$head.'b', '2222222'], $ids->ids);
    }
}
