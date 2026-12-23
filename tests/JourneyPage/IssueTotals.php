<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use DateTimeImmutable;
use Intakt\Core\Platform\Contract\FigureKind;
use Intakt\Core\Platform\Contract\Figures;

final readonly class IssueTotals
{
    private const string NAME = 'issue-totals';

    public function __construct(private DateTimeImmutable $today)
    {
    }

    /**
     * @param list<Issue> $issues
     */
    public function region(array $issues): PageRegion
    {
        if ([] === $issues) {
            return new PageRegion(self::NAME, 'No issue is recorded yet.');
        }

        $first = min(array_map(static fn (Issue $issue): DateTimeImmutable => $issue->created, $issues));
        $open = count(array_filter($issues, static fn (Issue $issue): bool => $issue->isOpen()));
        $done = count(array_filter($issues, static fn (Issue $issue): bool => $issue->isDone()));
        $opened = count($issues);

        return new PageRegion(self::NAME, implode("\n\n", [
            'From '.$first->format('Y-m-d').' to '.$this->today->format('Y-m-d').', the number of issues opened is '.$this->counted($opened).'. By their state today, done: '.$this->counted($done).', dropped: '.$this->counted($opened - $done - $open).', open: '.$this->counted($open).'.',
            new FigureSource(FigureKind::Counted, 'from the issues the GitHub API lists, without those closed as a duplicate')->line(),
        ]));
    }

    private function counted(int $count): string
    {
        return new Figures()->marked((string) $count, FigureKind::Counted);
    }
}
