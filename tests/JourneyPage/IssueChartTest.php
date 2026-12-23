<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(IssueChart::class)]
#[UsesClass(Issue::class)]
#[UsesClass(Moments::class)]
#[UsesClass(JourneyDates::class)]
#[UsesClass(DailyChart::class)]
#[UsesClass(ChartSeries::class)]
#[UsesClass(FigureSource::class)]
final class IssueChartTest extends TestCase
{
    public function testClosedAndOpenIssuesAreCountedAtTheEndOfEachWeek(): void
    {
        $chart = new IssueChart()->chart([
            $this->issue(new DateTimeImmutable('2026-10-27T00:00:00Z'), new DateTimeImmutable('2026-10-28T10:00:00Z')),
            $this->issue(new DateTimeImmutable('2026-10-31T09:00:00Z'), new DateTimeImmutable('2026-11-03T10:00:00Z')),
            $this->issue(new DateTimeImmutable('2026-11-04T09:00:00Z')),
            $this->issue(new DateTimeImmutable('2026-11-10T09:00:00Z')),
        ]);

        self::assertSame(['11-01', '11-08', '11-10'], $this->days($chart));
        self::assertSame([[1, 2, 2], [1, 1, 2]], $this->values($chart));
    }

    public function testADroppedIssueCountsAsClosedAndNoLongerAsOpen(): void
    {
        $chart = new IssueChart()->chart([
            $this->issue(new DateTimeImmutable('2026-10-27T09:00:00Z')),
            new Issue(null, new DateTimeImmutable('2026-10-27T09:00:00Z'), new DateTimeImmutable('2026-10-29T10:00:00Z'), true),
        ]);

        self::assertSame([[1], [1]], $this->values($chart));
    }

    public function testAnIssueClosedLateOnSundayCountsInThatWeekAndOneClosedOnMondayInTheNext(): void
    {
        $chart = new IssueChart()->chart([
            $this->issue(new DateTimeImmutable('2026-10-27T09:00:00Z'), new DateTimeImmutable('2026-11-01T23:59:59Z')),
            $this->issue(new DateTimeImmutable('2026-10-27T09:00:00Z'), new DateTimeImmutable('2026-11-02T00:00:00Z')),
        ]);

        self::assertSame(['11-01', '11-02'], $this->days($chart));
        self::assertSame([[1, 2], [1, 0]], $this->values($chart));
    }

    public function testALastEventOnASundayGivesThatSundayOnce(): void
    {
        $chart = new IssueChart()->chart([
            $this->issue(new DateTimeImmutable('2026-10-27T09:00:00Z'), new DateTimeImmutable('2026-11-08T12:00:00Z')),
        ]);

        self::assertSame(['11-01', '11-08'], $this->days($chart));
        self::assertSame([[0, 1], [1, 0]], $this->values($chart));
    }

    public function testAWeekWithoutAnEventKeepsTheCountsOfTheWeekBefore(): void
    {
        $chart = new IssueChart()->chart([
            $this->issue(new DateTimeImmutable('2026-10-27T09:00:00Z')),
            $this->issue(new DateTimeImmutable('2026-11-10T09:00:00Z')),
        ]);

        self::assertSame(['11-01', '11-08', '11-10'], $this->days($chart));
        self::assertSame([[0, 0, 0], [1, 1, 2]], $this->values($chart));
    }

    public function testNoIssuesGiveAChartWithoutPoints(): void
    {
        $chart = new IssueChart()->chart([]);

        self::assertSame([], $chart->days);
        self::assertSame([[], []], $this->values($chart));
    }

    private function issue(DateTimeImmutable $created, ?DateTimeImmutable $closed = null): Issue
    {
        return new Issue(null, $created, $closed, false);
    }

    /**
     * @return list<string>
     */
    private function days(DailyChart $chart): array
    {
        return array_map(static fn (DateTimeImmutable $day): string => $day->format('m-d'), $chart->days);
    }

    /**
     * @return list<list<?int>>
     */
    private function values(DailyChart $chart): array
    {
        return array_map(static fn (ChartSeries $series): array => $series->values, $chart->series);
    }
}
