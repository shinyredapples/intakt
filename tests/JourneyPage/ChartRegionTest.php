<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use DateTimeImmutable;
use Intakt\Core\Platform\Contract\FigureKind;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ChartRegion::class)]
#[UsesClass(DailyChart::class)]
#[UsesClass(ChartSeries::class)]
#[UsesClass(ChartForm::class)]
#[UsesClass(FigureSource::class)]
#[UsesClass(JourneyDates::class)]
#[UsesClass(PageRegion::class)]
#[UsesClass(TokenCharts::class)]
#[UsesClass(IssueChart::class)]
#[UsesClass(Issue::class)]
#[UsesClass(Moments::class)]
#[UsesClass(Usage::class)]
#[UsesClass(TokenUsage::class)]
#[UsesClass(UsageVendor::class)]
#[UsesClass(UsageAccount::class)]
#[UsesClass(UsageLane::class)]
final class ChartRegionTest extends TestCase
{
    public function testTheRegionShowsTheDrawingAndTheSameNumbersAsATable(): void
    {
        $chart = new DailyChart('two-series', 'Two series', ChartForm::GroupedBars, [new DateTimeImmutable('2026-10-27'), new DateTimeImmutable('2027-01-02')], [new ChartSeries('Created', [1200, 0]), new ChartSeries('Closed', [3, null])], new FigureSource(FigureKind::Counted, 'from the issues the GitHub API lists'));

        $region = new ChartRegion()->region($chart);

        self::assertSame('two-series', $region->name);
        self::assertSame(<<<'MD'
            ![Two series (counted)](journey/two-series.svg)

            Counted: from the issues the GitHub API lists.

            <details><summary>Two series (counted), as a table</summary><table><tr><th>Week to</th><th>Created (counted)</th><th>Closed (counted)</th></tr><tr><td>10-27</td><td>1,200</td><td>3</td></tr><tr><td>2027-01-02</td><td>0</td><td>none</td></tr></table></details>
            MD, $region->text);
    }

    public function testATokenChartNamesItsSeriesAsMeasuredAndSaysTheyComeFromTheUsageFile(): void
    {
        $chart = new TokenCharts()->charts(new Usage([new TokenUsage(new DateTimeImmutable('2026-10-27'), UsageVendor::Claude, UsageAccount::Claude1, UsageLane::Build, 5, 0)]), ['2026-10-27' => 1])[0];

        $region = new ChartRegion()->region($chart);

        self::assertStringContainsString('![Tokens per merged pull request, per week (measured)]', $region->text);
        self::assertStringContainsString("Measured: the week's tokens from the providers' usage answers in `docs/journey/usage.jsonl`, divided by the counted merges of the same days.", $region->text);
        self::assertStringContainsString('<th>Week to</th><th>Tokens per merge (measured)</th>', $region->text);
    }

    public function testAnIssueChartNamesItsSeriesAsCountedAndSaysTheyComeFromTheForgesApi(): void
    {
        $chart = new IssueChart()->chart([new Issue(null, new DateTimeImmutable('2026-10-27'), null, false)]);

        $region = new ChartRegion()->region($chart);

        self::assertStringContainsString('Counted: the issues closed so far and still open at the end of each week, from the GitHub API.', $region->text);
        self::assertStringContainsString('<th>Week to</th><th>Closed so far, done or dropped (counted)</th><th>Still open (counted)</th>', $region->text);
    }
}
