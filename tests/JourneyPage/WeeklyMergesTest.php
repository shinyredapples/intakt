<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(WeeklyMerges::class)]
#[CoversClass(Moments::class)]
#[CoversClass(JourneyDates::class)]
#[UsesClass(FigureSource::class)]
#[UsesClass(PageRegion::class)]
#[UsesClass(PullRequest::class)]
final class WeeklyMergesTest extends TestCase
{
    public function testEachWeekFromTheFirstMergeToTodayHasItsCountedMerges(): void
    {
        $merges = new Moments([new DateTimeImmutable('2026-10-27T09:00:00Z'), new DateTimeImmutable('2026-10-28T09:00:00Z'), new DateTimeImmutable('2026-11-10T09:00:00Z')]);

        $region = new WeeklyMerges(new DateTimeImmutable('2026-11-13T10:00:00Z'))->region($merges);

        self::assertSame('merges-per-week', $region->name);
        self::assertSame(<<<'MD'
            | Week (Monday to Sunday) | Pull requests merged (counted) |
            |---|---|
            | 10-26 to 11-01 | 2 |
            | 11-02 to 11-08 | 0 |
            | 11-09 to 11-15 | 1 (so far, to 11-13) |

            Counted: from the pull requests the GitHub API lists, by the UTC day of their merge.
            MD, $region->text);
    }

    public function testAMergeInTheLastSecondOfSundayBelongsToTheWeekThatEnds(): void
    {
        $merges = new Moments([new DateTimeImmutable('2026-11-01T23:59:59Z'), new DateTimeImmutable('2026-11-02T00:00:00Z')]);

        $region = new WeeklyMerges(new DateTimeImmutable('2026-11-02T00:00:00Z'))->region($merges);

        self::assertStringContainsString("| 10-26 to 11-01 | 1 |\n| 11-02 to 11-08 | 1 (so far, to 11-02) |", $region->text);
    }

    public function testMomentsBeforeAnEndLeaveOutTheOneAtTheEndItself(): void
    {
        $lastSecond = new DateTimeImmutable('2026-11-09T23:59:59Z');
        $midnight = new DateTimeImmutable('2026-11-10T00:00:00Z');

        self::assertSame([$lastSecond], new Moments([$midnight, $lastSecond])->before($midnight)->all);
    }

    public function testAWeekThatReachesIntoTheNextYearNamesThatYear(): void
    {
        $region = new WeeklyMerges(new DateTimeImmutable('2027-01-05T10:00:00Z'))->region(new Moments([new DateTimeImmutable('2026-12-28T09:00:00Z')]));

        self::assertStringContainsString("| 12-28 to 2027-01-03 | 1 |\n| 2027-01-04 to 2027-01-10 | 0 (so far, to 2027-01-05) |", $region->text);
    }

    public function testWithoutAMergeTheRegionSaysThereIsNoneYet(): void
    {
        self::assertSame('No pull request is merged yet.', new WeeklyMerges(new DateTimeImmutable('2026-11-13T10:00:00Z'))->region(Moments::ofMerges([new PullRequest(null)]))->text);
    }
}
