<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use DateTimeImmutable;
use Intakt\Core\Platform\Contract\FigureKind;
use Intakt\Core\Platform\Contract\Figures;

final readonly class ThisWeek
{
    /**
     * @param list<Milestone> $milestones
     */
    public function __construct(private DateTimeImmutable $today, private array $milestones)
    {
    }

    /**
     * @param list<Issue> $issues
     */
    public function region(Moments $merges, array $issues): PageRegion
    {
        $monday = JourneyDates::monday($this->today);
        $opened = new Moments(array_map(static fn (Issue $issue): DateTimeImmutable => $issue->created, $issues));
        $closed = new Moments(array_values(array_filter(array_map(static fn (Issue $issue): ?DateTimeImmutable => $issue->closed, $issues))));
        $figures = [
            'pull requests merged: '.$this->counted($merges->inWeekFrom($monday)).' (in the whole week before: '.$this->counted($merges->inWeekFrom($monday->modify('-7 days'))).')',
            'issues opened: '.$this->counted($opened->inWeekFrom($monday)),
            'issues closed, done or dropped: '.$this->counted($closed->inWeekFrom($monday)),
            'issues open now: '.$this->counted(count(array_filter($issues, static fn (Issue $issue): bool => $issue->isOpen()))),
        ];
        $source = new FigureSource(FigureKind::Counted, 'from the pull requests, issues and milestones the GitHub API lists, in weeks that start on Monday (UTC)');

        return new PageRegion('this-week', implode("\n", [
            '**Where we are this week** (from Monday '.$monday->format('Y-m-d').' to '.$this->today->format('Y-m-d').'): '.implode('; ', $figures).'.'.$this->milestone($issues),
            '',
            $source->line(),
        ]));
    }

    private function counted(int $count): string
    {
        return new Figures()->marked((string) $count, FigureKind::Counted);
    }

    /**
     * @param list<Issue> $issues
     */
    private function milestone(array $issues): string
    {
        $openOnes = array_filter($issues, static fn (Issue $issue): bool => $issue->isOpen());
        $current = array_first(array_filter(Milestone::byDueDate($this->milestones), static fn (Milestone $milestone): bool => [] !== $milestone->own($openOnes)));

        if (null === $current) {
            return '';
        }

        $done = array_filter($current->own($issues), static fn (Issue $issue): bool => $issue->isDone());

        return ' The first milestone by due date with an open issue is '.new ForgeText()->literal($current->title).': '.$this->counted(count($done)).' done, '.$this->counted(count($current->own($openOnes))).' open.';
    }
}
