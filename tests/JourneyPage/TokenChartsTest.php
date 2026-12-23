<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TokenCharts::class)]
#[UsesClass(Usage::class)]
#[UsesClass(TokenUsage::class)]
#[UsesClass(UsageAccount::class)]
#[UsesClass(UsageLane::class)]
#[UsesClass(UsageVendor::class)]
#[UsesClass(JourneyDates::class)]
#[UsesClass(DailyChart::class)]
#[UsesClass(ChartSeries::class)]
#[UsesClass(FigureSource::class)]
final class TokenChartsTest extends TestCase
{
    public function testTokensPerMergeIsTheOnlyTokenChart(): void
    {
        $charts = $this->charts([$this->on('2026-10-27', 6)], ['2026-10-27' => 2]);

        self::assertSame(['tokens-per-merge'], array_map(static fn (DailyChart $chart): string => $chart->name, $charts));
    }

    public function testTokensPerMergeDividesAWeeksTokensByItsMergesWithTheTokensOfDaysWithoutAMerge(): void
    {
        $perMerge = $this->charts([$this->on('2026-10-26', 10), $this->on('2026-10-27', 90), $this->on('2026-11-01', 21)], ['2026-10-26' => 1, '2026-10-27' => 3])[0];

        self::assertSame(['11-01'], $this->days($perMerge));
        self::assertSame([30], $perMerge->series[0]->values);
    }

    public function testASundayBelongsToTheWeekThatEndsAndAMondayToTheNext(): void
    {
        $perMerge = $this->charts([$this->on('2026-11-02', 5), $this->on('2026-11-01', 8)], ['2026-11-01' => 2, '2026-11-02' => 1])[0];

        self::assertSame(['11-01', '11-02'], $this->days($perMerge));
        self::assertSame([4, 5], $perMerge->series[0]->values);
    }

    public function testAWeekWithoutAMergeHasNoValue(): void
    {
        $perMerge = $this->charts([$this->on('2026-10-28', 4), $this->on('2026-11-04', 7), $this->on('2026-11-11', 6)], ['2026-10-28' => 1, '2026-11-11' => 2])[0];

        self::assertSame(['11-01', '11-08', '11-11'], $this->days($perMerge));
        self::assertSame([4, null, 3], $perMerge->series[0]->values);
    }

    public function testAWeekWithMergesButNoRecordedTokensHasZeroTokensPerMerge(): void
    {
        $perMerge = $this->charts([$this->on('2026-10-28', 4), $this->on('2026-11-11', 6)], ['2026-10-28' => 1, '2026-11-04' => 1, '2026-11-11' => 2])[0];

        self::assertSame([4, 0, 3], $perMerge->series[0]->values);
    }

    public function testReservedTokensAreDrawnInNoTokenChart(): void
    {
        $charts = $this->charts([$this->on('2026-10-27', 6, reserved: 4)], ['2026-10-27' => 2]);

        self::assertSame([[3]], array_map(static fn (DailyChart $chart): array => $chart->series[0]->values, $charts));
    }

    public function testAnEmptyUsageFileGivesAChartWithoutDays(): void
    {
        $perMerge = $this->charts([])[0];

        self::assertSame([], $perMerge->days);
        self::assertSame([], $perMerge->series[0]->values);
    }

    private function on(string $day, int $tokens, int $reserved = 0): TokenUsage
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $day, new DateTimeZone('UTC'));
        self::assertInstanceOf(DateTimeImmutable::class, $date);

        return new TokenUsage($date, UsageVendor::Claude, UsageAccount::Claude1, UsageLane::Build, $tokens, $reserved);
    }

    /**
     * @return list<string>
     */
    private function days(DailyChart $chart): array
    {
        return array_map(JourneyDates::short(...), $chart->days);
    }

    /**
     * @param list<TokenUsage>   $rows
     * @param array<string, int> $mergesPerDay
     *
     * @return list<DailyChart>
     */
    private function charts(array $rows, array $mergesPerDay = []): array
    {
        return new TokenCharts()->charts(new Usage($rows), $mergesPerDay);
    }
}
