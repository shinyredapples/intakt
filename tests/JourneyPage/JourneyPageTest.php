<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(JourneyPage::class)]
#[CoversClass(JourneyOutput::class)]
#[CoversClass(GlanceTable::class)]
#[UsesClass(ThisWeek::class)]
#[UsesClass(WeeklyMerges::class)]
#[UsesClass(TokenReading::class)]
#[UsesClass(Moments::class)]
#[UsesClass(ForgeText::class)]
#[UsesClass(GitHubReader::class)]
#[UsesClass(RecordedApi::class)]
#[UsesClass(UsageReader::class)]
#[UsesClass(Usage::class)]
#[UsesClass(TokenUsage::class)]
#[UsesClass(UsageAccount::class)]
#[UsesClass(UsageLane::class)]
#[UsesClass(UsageVendor::class)]
#[UsesClass(MarkedRegions::class)]
#[UsesClass(JourneyResource::class)]
#[UsesClass(JourneyDates::class)]
#[UsesClass(Issue::class)]
#[UsesClass(Milestone::class)]
#[UsesClass(PullRequest::class)]
#[UsesClass(PageRegion::class)]
#[UsesClass(TokenCharts::class)]
#[UsesClass(CountedMerges::class)]
#[UsesClass(IssueChart::class)]
#[UsesClass(DayRange::class)]
#[UsesClass(DailyChart::class)]
#[UsesClass(ChartSeries::class)]
#[UsesClass(FigureSource::class)]
#[UsesClass(ChartForm::class)]
#[UsesClass(ChartRegion::class)]
#[UsesClass(ChartCanvas::class)]
#[UsesClass(ChartPlot::class)]
#[UsesClass(ChartBar::class)]
#[UsesClass(ChartPalette::class)]
#[UsesClass(YScale::class)]
#[UsesClass(GroupedBarSvg::class)]
#[UsesClass(LineSvg::class)]
final class JourneyPageTest extends TestCase
{
    private const string FIXTURES = __DIR__.'/Fixtures';

    public function testTheGlanceTableHoldsTheNumbersTheApiAndTheUsageFileGive(): void
    {
        $page = $this->regenerated()->page;

        self::assertStringContainsString(<<<'MD'
            <!-- journey:begin glance -->

            | | |
            |---|---|
            | First merged pull request | 2026-10-26 |
            | Pull requests merged | 3 counted (to 2026-11-13) |
            | Issues closed | 5 counted (4 done, 1 dropped) |
            | Busiest day | 2 counted merges (2026-10-26) |
            | Tokens per merged pull request | 4.00M measured (12.00M measured tokens over 3 counted merges, both from 2026-10-26 to 2026-10-28; not included: 500000 estimated tokens reserved for killed steps) |

            Counted: from the pull requests and issues the GitHub API lists. Measured: the providers' usage answers in `docs/journey/usage.jsonl`. Estimated: the reservations in the same file, never added to the measured tokens.
            <!-- journey:end glance -->
            MD, $page);
    }

    public function testAMergeAfterTheLastUsageDayIsCountedButNeverDividesTheTokens(): void
    {
        $page = $this->regenerated(recorded: 'api-later')->page;

        self::assertStringContainsString('| Pull requests merged | 5 counted (to 2026-11-13) |', $page);
        self::assertStringContainsString('| Tokens per merged pull request | 3.00M measured (12.00M measured tokens over 4 counted merges, both from 2026-10-26 to 2026-10-28; ', $page);
    }

    public function testMergesOnlyOutsideTheUsageDaysGiveNoTokenFigure(): void
    {
        $merges = new Moments([new DateTimeImmutable('2026-10-26T09:00:00Z')]);

        $text = new GlanceTable(new MockClock('2026-11-13')->now(), [])->region([], $merges, new Usage([]))->text;

        self::assertStringContainsString('| Tokens per merged pull request | none yet |', $text);
    }

    public function testTheThisWeekLineStandsAtTheTopWithTheWeekOfTheClock(): void
    {
        $page = $this->regenerated()->page;

        self::assertStringStartsWith(<<<'MD'
            # Journey

            <!-- journey:begin this-week -->

            **Where we are this week** (from Monday 2026-11-09 to 2026-11-13): pull requests merged: 0 counted (in the whole week before: 0 counted); issues opened: 0 counted; issues closed, done or dropped: 2 counted; issues open now: 2 counted. The first milestone by due date with an open issue is M5 Demo: 1 counted done, 1 counted open.

            Counted: from the pull requests, issues and milestones the GitHub API lists, in weeks that start on Monday (UTC).
            <!-- journey:end this-week -->
            MD, $page);
    }

    public function testTheWeekIsTheUtcWeekWhateverTheClocksTimezone(): void
    {
        $page = $this->regenerated(now: new MockClock('2026-11-16 00:30:00', 'Europe/Warsaw'))->page;

        self::assertStringContainsString('(from Monday 2026-11-09 to 2026-11-15)', $page);
        self::assertStringContainsString('<tr><td>11-01</td><td>3</td></tr><tr><td>11-08</td><td>0</td></tr><tr><td>11-15</td><td>0</td></tr></table>', $page);
        self::assertStringNotContainsString('<td>11-16</td>', $page);
    }

    public function testARecordedEventAfterTheClocksDayIsCountedNowhereOnThePage(): void
    {
        $page = $this->regenerated(
            recorded: 'api-later',
            now: new MockClock('2026-11-09 08:00:00'),
        )->page;

        self::assertStringContainsString('(from Monday 2026-11-09 to 2026-11-09): pull requests merged: 0 counted (in the whole week before: 0 counted); issues opened: 0 counted; issues closed, done or dropped: 1 counted; issues open now: 3 counted.', $page);
        self::assertStringContainsString('<tr><td>11-01</td><td>4</td></tr><tr><td>11-08</td><td>0</td></tr><tr><td>11-09</td><td>0</td></tr>', $page);
        self::assertStringContainsString('| Pull requests merged | 4 counted (to 2026-11-09) |', $page);
        self::assertStringContainsString('| Issues closed | 4 counted (3 done, 1 dropped) |', $page);
        self::assertStringNotContainsString('<td>11-12</td>', $page);
    }

    public function testTokensReservedForKilledStepsStandBesideTheMeasuredTokensNeverInThem(): void
    {
        $tokens = $this->regeneratedTokens(908_000_000, 614, 21_000_000);

        self::assertStringContainsString('| Tokens per merged pull request | 1.48M measured (908M measured tokens over 614 counted merges, both from 2026-10-26 to 2026-10-26; not included: 21.00M estimated tokens reserved for killed steps) |', $tokens);
        self::assertStringContainsString('Estimated: the reservations in the same file, never added to the measured tokens.', $tokens);
    }

    public function testWithoutReservedTokensTheGlanceTableNamesNoEstimatedFigure(): void
    {
        $tokens = $this->regeneratedTokens(500, 2);

        self::assertStringNotContainsString('estimated', $tokens);
        self::assertStringNotContainsString('Estimated', $tokens);
    }

    public function testTheTokenChartRegionShowsItsDrawingItsWeeklyTableAndTheKeptMergeCounts(): void
    {
        $page = $this->regenerated()->page;

        self::assertStringContainsString(<<<'MD'
            <!-- journey:begin tokens-per-merge -->

            ![Tokens per merged pull request, per week (measured)](journey/tokens-per-merge.svg)

            Measured: the week's tokens from the providers' usage answers in `docs/journey/usage.jsonl`, divided by the counted merges of the same days.

            <details><summary>Tokens per merged pull request, per week (measured), as a table</summary><table><tr><th>Week to</th><th>Tokens per merge (measured)</th></tr><tr><td>10-28</td><td>4,000,000</td></tr></table></details>
            <!-- merges counted for usage sha256:4c57f6d07fef244adbbf6703f2b1369f256c7082783c26ff3682154ab813fecc: 2026-10-26=2 2026-10-27=1 -->
            <!-- journey:end tokens-per-merge -->
            MD, $page);
    }

    public function testTheMergesPerWeekRegionShowsItsDrawingAndItsWeeklyTable(): void
    {
        $output = $this->regenerated();

        self::assertStringContainsString(<<<'MD'
            <!-- journey:begin merges-per-week -->

            ![Pull requests merged per week (counted)](journey/merges-per-week.svg)

            Counted: the pull requests merged in each week, from the GitHub API.

            <details><summary>Pull requests merged per week (counted), as a table</summary><table><tr><th>Week to</th><th>Pull requests merged (counted)</th></tr><tr><td>11-01</td><td>3</td></tr><tr><td>11-08</td><td>0</td></tr><tr><td>11-13</td><td>0</td></tr></table></details>
            <!-- journey:end merges-per-week -->
            MD, $output->page);
        self::assertStringContainsString('<title>Pull requests merged per week (counted)</title>', $output->drawings['merges-per-week']);
    }

    public function testTheIssueChartRegionShowsClosedAndOpenIssuesAtTheEndOfEachWeek(): void
    {
        $page = $this->regenerated()->page;

        self::assertStringContainsString(<<<'MD'
            <!-- journey:begin issues-closed-and-open -->

            ![Issues closed and still open at the end of each week (counted)](journey/issues-closed-and-open.svg)

            Counted: the issues closed so far and still open at the end of each week, from the GitHub API.

            <details><summary>Issues closed and still open at the end of each week (counted), as a table</summary><table><tr><th>Week to</th><th>Closed so far, done or dropped (counted)</th><th>Still open (counted)</th></tr><tr><td>11-01</td><td>0</td><td>6</td></tr><tr><td>11-08</td><td>3</td><td>4</td></tr><tr><td>11-12</td><td>5</td><td>2</td></tr></table></details>
            <!-- journey:end issues-closed-and-open -->
            MD, $page);
    }

    public function testThePageDrawsItsThreeChartsByName(): void
    {
        self::assertSame(['merges-per-week', 'tokens-per-merge', 'issues-closed-and-open'], array_keys($this->regenerated()->drawings));
    }

    public function testARerunWithTheSameInputsChangesNothing(): void
    {
        $once = $this->regenerated();

        self::assertEquals($once, $this->regenerated($once->page));
    }

    public function testAKeptMergeCountOfZeroCountsTheMergesAgain(): void
    {
        $digest = (string) hash_file('sha256', self::FIXTURES.'/usage.jsonl');
        $kept = '<!-- merges counted for usage sha256:'.$digest.': 2026-10-26=0 2026-10-27=1 -->';
        $page = str_replace('<!-- journey:end tokens-per-merge -->', $kept."\n".'<!-- journey:end tokens-per-merge -->', (string) file_get_contents(self::FIXTURES.'/journey.md'));

        $regenerated = $this->regenerated($page)->page;

        self::assertStringContainsString('<!-- merges counted for usage sha256:'.$digest.': 2026-10-26=2 2026-10-27=1 -->', $regenerated);
        self::assertStringContainsString('<td>10-28</td><td>4,000,000</td>', $regenerated);
    }

    public function testATokenTotalOfAMillionOrMoreIsWrittenInMillions(): void
    {
        $tokens = $this->regeneratedTokens(908_000_000, 614);

        self::assertStringContainsString('| Tokens per merged pull request | 1.48M measured (908M measured tokens over 614 counted merges, both from 2026-10-26 to 2026-10-26) |', $tokens);
    }

    public function testTheGlanceTableShowsMeasuredTokensBesideCountedMergesNeverAsOneUnlabeledFigure(): void
    {
        $tokens = $this->regeneratedTokens(500, 2);

        self::assertStringContainsString('| Tokens per merged pull request | 250 measured (500 measured tokens over 2 counted merges, both from 2026-10-26 to 2026-10-26) |', $tokens);
    }

    public function testEveryCountRowOfTheGlanceTableCarriesTheCountedMarker(): void
    {
        $tokens = $this->regeneratedTokens(500, 2);

        self::assertStringContainsString('| Pull requests merged | 2 counted (to 2026-11-13) |', $tokens);
        self::assertStringContainsString('| Issues closed | 0 counted (0 done, 0 dropped) |', $tokens);
        self::assertStringContainsString('| Busiest day | 2 counted merges (2026-10-26) |', $tokens);
    }

    public function testATableWithoutMergesShowsNoTokenFigureToLabel(): void
    {
        $tokens = $this->regeneratedTokens(500, 0);

        self::assertStringContainsString('| Tokens per merged pull request | none yet |', $tokens);
    }

    private function regeneratedTokens(int $total, int $merges, int $reserved = 0): string
    {
        $usage = new Usage([new TokenUsage(new DateTimeImmutable('2026-10-26'), UsageVendor::Claude, UsageAccount::Claude1, UsageLane::Build, $total, $reserved)]);
        $merged = new Moments(array_fill(0, $merges, new DateTimeImmutable('2026-10-26')));
        $table = new GlanceTable(new MockClock('2026-11-13')->now(), $merged->perDay())->region([], $merged, $usage);

        return $table->text;
    }

    private function regenerated(?string $page = null, string $recorded = 'api', MockClock $now = new MockClock('2026-11-13 10:00:00')): JourneyOutput
    {
        $journey = new JourneyPage(new GitHubReader(new RecordedApi(self::FIXTURES.'/'.$recorded)), new UsageReader(), $now);

        return $journey->regenerated($page ?? (string) file_get_contents(self::FIXTURES.'/journey.md'), self::FIXTURES.'/usage.jsonl');
    }
}
