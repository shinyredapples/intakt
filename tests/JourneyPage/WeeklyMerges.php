<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use DateTimeImmutable;
use Intakt\Core\Platform\Contract\FigureKind;

// The weeks run to today, not to the last merge, so a week without a merge shows as such instead of a chart that seems to have stopped.
final readonly class WeeklyMerges
{
    public function __construct(private DateTimeImmutable $today)
    {
    }

    public function chart(Moments $merges): DailyChart
    {
        $weeks = [] === $merges->all ? [] : JourneyDates::weekEnds(min($merges->all), $this->today);

        return new DailyChart(
            'merges-per-week',
            'Pull requests merged per week',
            ChartForm::GroupedBars,
            $weeks,
            [new ChartSeries('Pull requests merged', array_map(static fn (DateTimeImmutable $end): int => $merges->inWeekFrom(JourneyDates::monday($end)), $weeks))],
            new FigureSource(FigureKind::Counted, 'the pull requests merged in each week, from the GitHub API'),
        );
    }
}
