<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TokenCharts::class)]
#[CoversClass(DayRange::class)]
#[UsesClass(Usage::class)]
#[UsesClass(TokenUsage::class)]
#[UsesClass(UsageAccount::class)]
#[UsesClass(UsageLane::class)]
#[UsesClass(UsageVendor::class)]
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

    public function testEveryDayFromTheFirstToTheLastUsageDayIsADayOfTheChart(): void
    {
        $perMerge = $this->charts([$this->on('2026-10-30', 1), $this->on('2026-10-28', 4)], ['2026-10-28' => 1, '2026-10-29' => 1, '2026-10-30' => 1])[0];

        self::assertSame(['10-28', '10-29', '10-30'], array_map(static fn (DateTimeImmutable $day): string => $day->format('m-d'), $perMerge->days));
        self::assertSame([4, 0, 1], $perMerge->series[0]->values);
    }

    public function testTokensPerMergeDividesADaysTokensByItsMergesAndLeavesADayWithoutAMergeEmpty(): void
    {
        $perMerge = $this->charts([$this->on('2026-10-27', 7), $this->on('2026-10-28', 4)], ['2026-10-27' => 2])[0];

        self::assertSame([3, null], $perMerge->series[0]->values);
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
