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
#[CoversClass(MilestoneTable::class)]
#[UsesClass(ThisWeek::class)]
#[UsesClass(WeeklyMerges::class)]
#[UsesClass(TokenTotals::class)]
#[UsesClass(AccountDays::class)]
#[UsesClass(IssueTotals::class)]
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
#[UsesClass(MermaidTimeline::class)]
#[UsesClass(Timeline::class)]
#[UsesClass(TimelineSection::class)]
#[UsesClass(TimelinePeriod::class)]
#[UsesClass(TimelineSvg::class)]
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

            Counted: from the pull requests and issues the GitHub API lists. Measured: the providers' usage answers, summed per day from the `tokens` field of `docs/journey/usage.jsonl`. Estimated: the reservations of steps that were killed before they reported usage, from the `reserved` field of `docs/journey/usage.jsonl` and never added to the measured tokens.

            The token figures and the merges they are divided by run from 2026-10-26 to 2026-10-28, the days in `docs/journey/usage.jsonl`; all other counts run to 2026-11-13, the day the page was generated.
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
        self::assertStringEndsWith("\n\nAll counts run to 2026-11-13, the day the page was generated.", $text);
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
        self::assertStringContainsString("| Week to | Pull requests merged (counted) |\n|---|---|\n| 11-01 | 3 |\n| 11-08 | 0 |\n| 11-15 | 0 |\n\n", $page);
        self::assertStringNotContainsString('| 11-16 |', $page);
    }

    public function testARecordedEventAfterTheClocksDayIsCountedNowhereOnThePage(): void
    {
        $page = $this->regenerated(
            recorded: 'api-later',
            now: new MockClock('2026-11-09 08:00:00'),
        )->page;

        self::assertStringContainsString('(from Monday 2026-11-09 to 2026-11-09): pull requests merged: 0 counted (in the whole week before: 0 counted); issues opened: 0 counted; issues closed, done or dropped: 1 counted; issues open now: 3 counted.', $page);
        self::assertStringContainsString("| 11-01 | 4 |\n| 11-08 | 0 |\n| 11-09 | 0 |\n", $page);
        self::assertStringContainsString('| Pull requests merged | 4 counted (to 2026-11-09) |', $page);
        self::assertStringContainsString('| Issues closed | 4 counted (3 done, 1 dropped) |', $page);
        self::assertStringNotContainsString('| 11-12 |', $page);
    }

    public function testTheTokenTotalsAreGenerated(): void
    {
        $page = $this->regenerated()->page;

        self::assertStringContainsString("<!-- journey:begin token-totals -->\n\nFrom 2026-10-26 to 2026-10-28 the loop spent 12.00M measured tokens", $page);
    }

    public function testTheDatedSentencesOnTheAccountsAndTheIssuesAreGenerated(): void
    {
        $page = $this->regenerated()->page;

        self::assertStringContainsString("<!-- journey:begin account-days -->\n\nThe Claude API key spent 1.00M measured tokens, first on 2026-10-28 and last on 2026-10-28.\n", $page);
        self::assertStringContainsString("<!-- journey:begin issue-totals -->\n\nFrom 2026-10-27 to 2026-11-13, the number of issues opened is 7 counted. By their state today, done: 4 counted, dropped: 1 counted, open: 2 counted.\n", $page);
    }

    public function testTokensReservedForKilledStepsStandBesideTheMeasuredTokensNeverInThem(): void
    {
        $tokens = $this->regeneratedTokens(908_000_000, 614, 21_000_000);

        self::assertStringContainsString('| Tokens per merged pull request | 1.48M measured (908M measured tokens over 614 counted merges, both from 2026-10-26 to 2026-10-26; not included: 21.00M estimated tokens reserved for killed steps) |', $tokens);
        self::assertStringContainsString('Estimated: the reservations of steps', $tokens);
    }

    public function testWithoutReservedTokensTheGlanceTableNamesNoEstimatedFigure(): void
    {
        $tokens = $this->regeneratedTokens(500, 2);

        self::assertStringNotContainsString('estimated', $tokens);
        self::assertStringNotContainsString('Estimated', $tokens);
    }

    public function testTheMilestoneTableHoldsOneRowPerMilestoneByDueDate(): void
    {
        $page = $this->regenerated()->page;

        self::assertStringContainsString(<<<'MD'
            <!-- journey:begin milestones -->

            | Milestone | Goal | Due | Last issue closed | Done / open (counted) |
            |---|---|---|---|---|
            | M0 Unblock | fixes the build loop needed first | 10-27 | 11-05 | 2 / 0 |
            | M5 Demo | \`docker compose up\` \| the path | 11-21 | open | 1 / 1 |
            | M8 Switch |  | 2027-01-07 | open | 0 / 1 |

            Counted: from the issues the GitHub API lists, by each issue's milestone.
            <!-- journey:end milestones -->
            MD, $page);
    }

    public function testTheTokenChartRegionShowsItsDrawingItsWeeklyTableAndTheKeptMergeCounts(): void
    {
        $page = $this->regenerated()->page;

        self::assertStringContainsString(<<<'MD'
            <!-- journey:begin tokens-per-merge -->

            ![Tokens per merged pull request, per week (measured)](journey/tokens-per-merge.svg)

            Measured: the week's tokens from the providers' usage answers, summed per day from the `tokens` field of `docs/journey/usage.jsonl`, divided by the pull requests merged in the same days, counted from the GitHub API, in weeks from Monday to Sunday (UTC), each named by its last day; the first and the last one hold only the days the file covers.

            <details markdown="1"><summary>Tokens per merged pull request, per week (measured), as a table</summary>

            | Week to | Tokens per merge (measured) |
            |---|---|
            | 10-28 | 4,000,000 |

            </details>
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

            Counted: from the pull requests the GitHub API lists, by the UTC day of their merge, in weeks from Monday to Sunday, each named by its last day; the last one runs to the day the page was generated.

            <details markdown="1"><summary>Pull requests merged per week (counted), as a table</summary>

            | Week to | Pull requests merged (counted) |
            |---|---|
            | 11-01 | 3 |
            | 11-08 | 0 |
            | 11-13 | 0 |

            </details>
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

            Counted: from the issues the GitHub API lists, without those closed as a duplicate, at the end of each Sunday (UTC), and in the last row up to the latest creation or closing.

            <details markdown="1"><summary>Issues closed and still open at the end of each week (counted), as a table</summary>

            | Week to | Closed so far, done or dropped (counted) | Still open (counted) |
            |---|---|---|
            | 11-01 | 0 | 6 |
            | 11-08 | 3 | 4 |
            | 11-12 | 5 | 2 |

            </details>
            <!-- journey:end issues-closed-and-open -->
            MD, $page);
    }

    public function testThePageDrawsItsThreeChartsAndTheTimelineByName(): void
    {
        $drawings = $this->regenerated()->drawings;

        self::assertSame(['merges-per-week', 'tokens-per-merge', 'issues-closed-and-open', 'timeline'], array_keys($drawings));
        self::assertStringContainsString('Hackathon deadline 18:00 CET, repository public', $drawings['timeline']);
    }

    public function testTheTimelineBlockStaysAsItIsOnThePage(): void
    {
        $page = $this->regenerated()->page;

        self::assertStringContainsString("```mermaid\ntimeline\n    title Intakt & friends\n", $page);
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
        self::assertStringContainsString('| 10-28 | 4,000,000 |', $regenerated);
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
