<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use DateTimeImmutable;
use Intakt\Core\Platform\Contract\FigureKind;

// The weeks run to today, not to the last merge, so a week without a merge shows as such instead of a table that seems to have stopped.
final readonly class WeeklyMerges
{
    private const string NAME = 'merges-per-week';

    public function __construct(private DateTimeImmutable $today)
    {
    }

    public function region(Moments $merges): PageRegion
    {
        if ([] === $merges->all) {
            return new PageRegion(self::NAME, 'No pull request is merged yet.');
        }

        $rows = [];

        for ($monday = JourneyDates::monday(min($merges->all)); $monday <= $this->today; $monday = $monday->modify('+7 days')) {
            $rows[] = $this->row($monday, $merges->inWeekFrom($monday));
        }

        $counted = new FigureSource(FigureKind::Counted, 'from the pull requests the GitHub API lists, by the UTC day of their merge');

        return new PageRegion(self::NAME, implode("\n", ['| Week (Monday to Sunday) | Pull requests merged ('.$counted->kind->value.') |', '|---|---|', ...$rows, '', $counted->line()]));
    }

    private function row(DateTimeImmutable $monday, int $merged): string
    {
        $soFar = $monday->modify('+7 days') > $this->today ? ' (so far, to '.JourneyDates::short($this->today).')' : '';

        return '| '.JourneyDates::short($monday).' to '.JourneyDates::short($monday->modify('+6 days')).' | '.number_format($merged).$soFar.' |';
    }
}
