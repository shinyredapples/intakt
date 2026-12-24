<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use DateTimeImmutable;

// The table holds the same numbers as the chart, so a reader who cannot tell its colors apart, or cannot see it, misses nothing.
final readonly class ChartRegion
{
    public function region(DailyChart $chart): PageRegion
    {
        $header = $this->row('th', ['Week to', ...array_map(static fn (ChartSeries $series): string => $chart->labeled($series->label), $chart->series)]);
        $rows = array_map(fn (int $day, DateTimeImmutable $date): string => $this->row('td', [JourneyDates::short($date), ...$this->cells($chart, $day)]), array_keys($chart->days), $chart->days);

        return new PageRegion($chart->name, implode("\n", [
            '!['.$chart->caption().'](journey/'.$chart->name.'.svg)',
            '',
            $chart->source->line(),
            '',
            // HTML on one line, because a Markdown table would make the page a line longer per chart every week.
            '<details><summary>'.$chart->caption().', as a table</summary><table>'.$header.implode('', $rows).'</table></details>',
        ]));
    }

    /**
     * @param list<string> $cells
     */
    private function row(string $cell, array $cells): string
    {
        return '<tr>'.implode('', array_map(static fn (string $text): string => '<'.$cell.'>'.$text.'</'.$cell.'>', $cells)).'</tr>';
    }

    /**
     * @return list<string>
     */
    private function cells(DailyChart $chart, int $day): array
    {
        return array_map(static fn (ChartSeries $series): string => null === $series->values[$day] ? 'none' : number_format($series->values[$day]), $chart->series);
    }
}
