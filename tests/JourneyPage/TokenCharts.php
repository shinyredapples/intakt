<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use DateTimeImmutable;
use Intakt\Core\Platform\Contract\FigureKind;

// Only measured tokens are drawn, since adding estimated reservations would mix kinds; days and merges come from the usage file and its kept counts, so the chart changes only with it.
final readonly class TokenCharts
{
    public const string PER_MERGE = 'tokens-per-merge';
    public const string USAGE = "the providers' usage answers, summed per day from the `tokens` field of `docs/journey/usage.jsonl`";
    public const string RESERVED = 'the reservations of steps that were killed before they reported usage, from the `reserved` field of `docs/journey/usage.jsonl` and never added to the measured tokens';

    /**
     * @param array<string, int> $mergesPerDay
     *
     * @return list<DailyChart>
     */
    public function charts(Usage $usage, array $mergesPerDay): array
    {
        $days = new DayRange()->days(array_map(static fn (TokenUsage $row): DateTimeImmutable => $row->day, $usage->rows));
        $perMerge = new FigureSource(FigureKind::Measured, "the day's tokens from ".self::USAGE.', divided by the pull requests merged that day, counted from the GitHub API');

        return [
            new DailyChart(self::PER_MERGE, 'Tokens per merged pull request', ChartForm::Line, $days, [$this->perMerge($usage, $mergesPerDay, $days)], $perMerge),
        ];
    }

    /**
     * @param array<string, int>      $merges
     * @param list<DateTimeImmutable> $days
     */
    private function perMerge(Usage $usage, array $merges, array $days): ChartSeries
    {
        $tokens = $this->tokensPerDay($usage->rows);
        $values = array_map(static fn (DateTimeImmutable $day): ?int => isset($merges[$day->format('Y-m-d')]) ? intdiv($tokens[$day->format('Y-m-d')] ?? 0, $merges[$day->format('Y-m-d')]) : null, $days);

        return new ChartSeries('Tokens per merge', $values);
    }

    /**
     * @param list<TokenUsage> $rows
     *
     * @return array<string, int>
     */
    private function tokensPerDay(array $rows): array
    {
        $tokens = [];

        foreach ($rows as $row) {
            $tokens[$row->day->format('Y-m-d')] = ($tokens[$row->day->format('Y-m-d')] ?? 0) + $row->tokens;
        }

        return $tokens;
    }
}
