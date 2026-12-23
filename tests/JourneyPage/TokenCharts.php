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
        $recorded = array_map(static fn (TokenUsage $row): DateTimeImmutable => $row->day, $usage->rows);
        $weeks = [] === $recorded ? [] : JourneyDates::weekEnds(min($recorded), max($recorded));
        $perMerge = new FigureSource(FigureKind::Measured, "the week's tokens from ".self::USAGE.', divided by the pull requests merged in the same days, counted from the GitHub API, in weeks from Monday to Sunday (UTC), each named by its last day; the first and the last one hold only the days the file covers');

        return [
            new DailyChart(self::PER_MERGE, 'Tokens per merged pull request, per week', ChartForm::Line, $weeks, [$this->perMerge($usage, $mergesPerDay, $weeks)], $perMerge),
        ];
    }

    /**
     * @param array<string, int>      $mergesPerDay
     * @param list<DateTimeImmutable> $weeks
     */
    private function perMerge(Usage $usage, array $mergesPerDay, array $weeks): ChartSeries
    {
        $tokensPerDay = $this->tokensPerDay($usage->rows);
        $values = array_map(function (DateTimeImmutable $end) use ($tokensPerDay, $mergesPerDay): ?int {
            $merges = $this->inWeekTo($end, $mergesPerDay);

            return 0 === $merges ? null : intdiv($this->inWeekTo($end, $tokensPerDay), $merges);
        }, $weeks);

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

    /**
     * @param array<string, int> $perDay
     */
    private function inWeekTo(DateTimeImmutable $end, array $perDay): int
    {
        $monday = JourneyDates::monday($end)->format('Y-m-d');
        $last = $end->format('Y-m-d');

        return array_sum(array_filter($perDay, static fn (string $day): bool => $day >= $monday && $day <= $last, ARRAY_FILTER_USE_KEY));
    }
}
