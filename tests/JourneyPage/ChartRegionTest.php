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

            <details markdown="1"><summary>Two series (counted), as a table</summary>

            | Week to | Created (counted) | Closed (counted) |
            |---|---|---|
            | 10-27 | 1,200 | 3 |
            | 2027-01-02 | 0 | none |

            </details>
            MD, $region->text);
    }

    public function testATokenChartNamesItsSeriesAsMeasuredAndSaysTheyComeFromTheUsageFile(): void
    {
        $chart = new TokenCharts()->charts(new Usage([new TokenUsage(new DateTimeImmutable('2026-10-27'), UsageVendor::Claude, UsageAccount::Claude1, UsageLane::Build, 5, 0)]), ['2026-10-27' => 1])[0];

        $region = new ChartRegion()->region($chart);

        self::assertStringContainsString('![Tokens per merged pull request, per week (measured)]', $region->text);
        self::assertStringContainsString("Measured: the week's tokens from the providers' usage answers, summed per day from the `tokens` field of `docs/journey/usage.jsonl`, divided by the pull requests merged in the same days, counted from the GitHub API, in weeks from Monday to Sunday (UTC), each named by its last day; the first and the last one hold only the days the file covers.", $region->text);
        self::assertStringContainsString('| Week to | Tokens per merge (measured) |', $region->text);
    }

    public function testAnIssueChartNamesItsSeriesAsCountedAndSaysTheyComeFromTheForgesApi(): void
    {
        $chart = new IssueChart()->chart([new Issue(null, new DateTimeImmutable('2026-10-27'), null, false)]);

        $region = new ChartRegion()->region($chart);

        self::assertStringContainsString('Counted: from the issues the GitHub API lists, without those closed as a duplicate, at the end of each Sunday (UTC), and in the last row up to the latest creation or closing.', $region->text);
        self::assertStringContainsString('| Week to | Closed so far, done or dropped (counted) | Still open (counted) |', $region->text);
    }
}
