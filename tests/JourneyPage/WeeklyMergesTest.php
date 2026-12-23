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
#[UsesClass(DailyChart::class)]
#[UsesClass(ChartSeries::class)]
#[UsesClass(FigureSource::class)]
#[UsesClass(PullRequest::class)]
final class WeeklyMergesTest extends TestCase
{
    public function testEachWeekFromTheFirstMergeToTodayHasItsCountedMergesAndAnEmptyWeekHasZero(): void
    {
        $merges = new Moments([new DateTimeImmutable('2026-10-27T09:00:00Z'), new DateTimeImmutable('2026-10-28T09:00:00Z'), new DateTimeImmutable('2026-11-10T09:00:00Z')]);

        $chart = new WeeklyMerges(new DateTimeImmutable('2026-11-13T10:00:00Z'))->chart($merges);

        self::assertSame('merges-per-week', $chart->name);
        self::assertSame(['11-01', '11-08', '11-13'], $this->days($chart));
        self::assertSame([2, 0, 1], $chart->series[0]->values);
    }

    public function testTheChartSaysThatItsWeeksAreCountedAndHowTheyAreNamed(): void
    {
        $chart = new WeeklyMerges(new DateTimeImmutable('2026-11-13T10:00:00Z'))->chart(new Moments([]));

        self::assertSame('Pull requests merged per week (counted)', $chart->caption());
        self::assertSame('Counted: from the pull requests the GitHub API lists, by the UTC day of their merge, in weeks from Monday to Sunday, each named by its last day; the last one runs to the day the page was generated.', $chart->source->line());
    }

    public function testAMergeInTheLastSecondOfSundayBelongsToTheWeekThatEnds(): void
    {
        $merges = new Moments([new DateTimeImmutable('2026-11-01T23:59:59Z'), new DateTimeImmutable('2026-11-02T00:00:00Z')]);

        $chart = new WeeklyMerges(new DateTimeImmutable('2026-11-02T00:00:00Z'))->chart($merges);

        self::assertSame(['11-01', '11-02'], $this->days($chart));
        self::assertSame([1, 1], $chart->series[0]->values);
    }

    public function testATodayOnASundayEndsTheLastWeekOnce(): void
    {
        $chart = new WeeklyMerges(new DateTimeImmutable('2026-11-08T23:59:59Z'))->chart(new Moments([new DateTimeImmutable('2026-10-26T00:00:00Z')]));

        self::assertSame(['11-01', '11-08'], $this->days($chart));
        self::assertSame([1, 0], $chart->series[0]->values);
    }

    public function testMomentsBeforeAnEndLeaveOutTheOneAtTheEndItself(): void
    {
        $lastSecond = new DateTimeImmutable('2026-11-09T23:59:59Z');
        $midnight = new DateTimeImmutable('2026-11-10T00:00:00Z');

        self::assertSame([$lastSecond], new Moments([$midnight, $lastSecond])->before($midnight)->all);
    }

    public function testAWeekThatEndsInTheNextYearNamesThatYear(): void
    {
        $chart = new WeeklyMerges(new DateTimeImmutable('2027-01-05T10:00:00Z'))->chart(new Moments([new DateTimeImmutable('2026-12-28T09:00:00Z')]));

        self::assertSame(['2027-01-03', '2027-01-05'], $this->days($chart));
        self::assertSame([1, 0], $chart->series[0]->values);
    }

    public function testWithoutAMergeTheChartHasNoWeeks(): void
    {
        $chart = new WeeklyMerges(new DateTimeImmutable('2026-11-13T10:00:00Z'))->chart(Moments::ofMerges([new PullRequest(null)]));

        self::assertSame([], $chart->days);
        self::assertSame([], $chart->series[0]->values);
    }

    /**
     * @return list<string>
     */
    private function days(DailyChart $chart): array
    {
        return array_map(JourneyDates::short(...), $chart->days);
    }
}
