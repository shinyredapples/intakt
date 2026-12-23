<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use DateTimeImmutable;
use Intakt\Core\Platform\Contract\FigureKind;

// The weeks run from the first issue to the last creation or closing, not to today, so a rerun on a later day draws the same chart.
final readonly class IssueChart
{
    /**
     * @param list<Issue> $issues
     */
    public function chart(array $issues): DailyChart
    {
        $created = array_map(static fn (Issue $issue): DateTimeImmutable => $issue->created, $issues);
        $closed = array_values(array_filter(array_map(static fn (Issue $issue): ?DateTimeImmutable => $issue->closed, $issues)));
        $days = $this->weekEnds([...$created, ...$closed]);
        $createdSoFar = $this->soFar($created, $days);
        $closedSoFar = $this->soFar($closed, $days);

        return new DailyChart(
            'issues-closed-and-open',
            'Issues closed and still open at the end of each week',
            ChartForm::GroupedBars,
            $days,
            [
                new ChartSeries('Closed so far, done or dropped', $closedSoFar),
                new ChartSeries('Still open', array_map(static fn (int $opened, int $done): int => $opened - $done, $createdSoFar, $closedSoFar)),
            ],
            new FigureSource(FigureKind::Counted, 'from the issues the GitHub API lists, without those closed as a duplicate, at the end of each Sunday (UTC), and in the last row up to the latest creation or closing'),
        );
    }

    /**
     * @param list<DateTimeImmutable> $moments
     *
     * @return list<DateTimeImmutable>
     */
    private function weekEnds(array $moments): array
    {
        if ([] === $moments) {
            return [];
        }

        $last = max($moments)->setTime(0, 0);
        $days = [];

        for ($sunday = JourneyDates::monday(min($moments))->modify('+6 days'); $sunday < $last; $sunday = $sunday->modify('+7 days')) {
            $days[] = $sunday;
        }

        return [...$days, $last];
    }

    /**
     * @param list<DateTimeImmutable> $moments
     * @param list<DateTimeImmutable> $days
     *
     * @return list<int>
     */
    private function soFar(array $moments, array $days): array
    {
        $all = new Moments($moments);

        return array_map(static fn (DateTimeImmutable $day): int => count($all->before($day->modify('+1 day'))->all), $days);
    }
}
