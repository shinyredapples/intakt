<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use DateTimeImmutable;
use Intakt\Core\Platform\Contract\FigureKind;
use Intakt\Core\Platform\Contract\Figures;

// Rows are limited to what the API and the usage file can give, because a first commit or a first release has no source there.
final readonly class GlanceTable
{
    private Figures $figures;
    private TokenReading $reading;
    private int $mergesOnUsageDays;

    /**
     * @param array<string, int> $mergesPerUsageDay
     */
    public function __construct(private DateTimeImmutable $today, array $mergesPerUsageDay)
    {
        $this->figures = new Figures();
        $this->reading = new TokenReading();
        $this->mergesOnUsageDays = array_sum($mergesPerUsageDay);
    }

    /**
     * @param list<Issue> $issues
     */
    public function region(array $issues, Moments $merges, Usage $usage): PageRegion
    {
        $perDay = $merges->perDay();
        $rows = [
            ['First merged pull request', [] === $perDay ? 'none yet' : array_key_first($perDay)],
            ['Pull requests merged', $this->counted(count($merges->all)).' (to '.$this->today->format('Y-m-d').')'],
            ['Issues closed', $this->closed($issues)],
            ['Busiest day', [] === $perDay ? 'none yet' : $this->counted(max($perDay)).' merges ('.array_search(max($perDay), $perDay, true).')'],
            ['Tokens per merged pull request', 0 === $this->mergesOnUsageDays ? 'none yet' : $this->perMerge($usage)],
        ];
        $sources = [
            new FigureSource(FigureKind::Counted, 'from the pull requests and issues the GitHub API lists'),
            new FigureSource(FigureKind::Measured, TokenCharts::USAGE),
            ...($this->mergesOnUsageDays > 0 && $usage->reserved() > 0 ? [new FigureSource(FigureKind::Estimated, TokenCharts::RESERVED)] : []),
        ];

        return new PageRegion('glance', implode("\n", [
            '| | |',
            '|---|---|',
            ...array_map(static fn (array $row): string => '| '.$row[0].' | '.$row[1].' |', $rows),
            '',
            implode(' ', array_map(static fn (FigureSource $source): string => $source->line(), $sources)),
            '',
            $this->days($usage),
        ]));
    }

    private function counted(int $count): string
    {
        return $this->figures->marked((string) $count, FigureKind::Counted);
    }

    /**
     * @param list<Issue> $issues
     */
    private function closed(array $issues): string
    {
        $dropped = count(array_filter($issues, static fn (Issue $issue): bool => $issue->dropped && !$issue->isOpen()));
        $done = count(array_filter($issues, static fn (Issue $issue): bool => $issue->isDone()));

        return $this->counted($done + $dropped).' ('.$done.' done, '.$dropped.' dropped)';
    }

    // The parts, and the estimated reserved tokens apart from them, stand beside the ratio with their own markers, because a ratio or a total alone would hide that it mixes kinds.
    private function perMerge(Usage $usage): string
    {
        $apart = $usage->reserved() > 0 ? '; not included: '.$this->reading->estimated($usage->reserved()).' tokens reserved for killed steps' : '';

        return $this->reading->measured(intdiv($usage->total(), $this->mergesOnUsageDays)).' ('.$this->reading->measured($usage->total()).' tokens over '.$this->counted($this->mergesOnUsageDays).' merges, both from '.$usage->period().$apart.')';
    }

    private function days(Usage $usage): string
    {
        $today = $this->today->format('Y-m-d').', the day the page was generated.';

        return [] === $usage->rows
            ? 'All counts run to '.$today
            : 'The token figures and the merges they are divided by run from '.$usage->period().', the days in `docs/journey/usage.jsonl`; all other counts run to '.$today;
    }
}
