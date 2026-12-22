<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use DateTimeZone;
use Symfony\Component\Clock\ClockInterface;

final readonly class JourneyPage
{
    public function __construct(
        private GitHubReader $github,
        private UsageReader $usage,
        private ClockInterface $clock,
    ) {
    }

    public function regenerated(string $page, string $usageFile): JourneyOutput
    {
        // GitHub's moments are UTC, so today is the UTC day too: otherwise a week could start on another day than its merges.
        $today = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
        // The page says its counts run to today, so a recorded event after today must not be in any of them.
        $tomorrow = $today->modify('tomorrow');
        $issues = Issue::before($this->github->issues(), $tomorrow);
        $merges = Moments::ofMerges($this->github->pullRequests())->before($tomorrow);
        $milestones = $this->github->milestones();
        $usage = $this->usage->usageIn($usageFile);
        $usageDigest = hash_file('sha256', $usageFile);

        if (false === $usageDigest) {
            throw new JourneyInputFailed('cannot read '.$usageFile);
        }

        $mergesPerUsageDay = new CountedMerges()->keptOn($page, $usageDigest) ?? new CountedMerges()->countedFor($usage, $merges);
        $charts = [...new TokenCharts()->charts($usage, $mergesPerUsageDay), ...new IssueCharts()->charts($issues)];
        $countedMerges = new CountedMerges()->line($usageDigest, $mergesPerUsageDay);
        $regenerated = new MarkedRegions()->replaced($page, [
            new ThisWeek($today, $milestones)->region($merges, $issues),
            new GlanceTable($today, $mergesPerUsageDay)->region($issues, $merges, $usage),
            new WeeklyMerges($today)->region($merges),
            new TokenTotals()->region($usage),
            new AccountDays()->region($usage),
            new IssueTotals($today)->region($issues),
            ...array_map(fn (DailyChart $chart): PageRegion => $this->region($chart, $countedMerges), $charts),
            new MilestoneTable()->region($milestones, $issues),
        ]);
        $timeline = new TimelineSvg()->svg(new MermaidTimeline()->in($page));

        return new JourneyOutput(
            $regenerated,
            [...array_combine(array_map(static fn (DailyChart $chart): string => $chart->name, $charts), array_map($this->drawn(...), $charts)), 'timeline' => $timeline],
        );
    }

    // The counts go inside the markers of the chart that uses them, because only marked regions may change.
    private function region(DailyChart $chart, string $countedMerges): PageRegion
    {
        $region = new ChartRegion()->region($chart);

        return TokenCharts::PER_MERGE === $chart->name ? new PageRegion($region->name, $region->text."\n".$countedMerges) : $region;
    }

    private function drawn(DailyChart $chart): string
    {
        return match ($chart->form) {
            ChartForm::StackedBars => new StackedBarSvg()->svg($chart),
            ChartForm::GroupedBars => new GroupedBarSvg()->svg($chart),
            ChartForm::Line => new LineSvg()->svg($chart),
        };
    }
}
