<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use DateTimeImmutable;
use Intakt\Core\Platform\Contract\FigureKind;

final readonly class MilestoneTable
{
    /**
     * @param list<Milestone> $milestones
     * @param list<Issue>     $issues
     */
    public function region(array $milestones, array $issues): PageRegion
    {
        $rows = array_map(fn (Milestone $milestone): string => $this->row($milestone, $issues), Milestone::byDueDate($milestones));

        $counted = new FigureSource(FigureKind::Counted, "from the issues the GitHub API lists, by each issue's milestone");

        return new PageRegion('milestones', implode("\n", ['| Milestone | Goal | Due | Last issue closed | Done / open ('.$counted->kind->value.') |', '|---|---|---|---|---|', ...$rows, '', $counted->line()]));
    }

    /**
     * @param list<Issue> $all
     */
    private function row(Milestone $milestone, array $all): string
    {
        $issues = $milestone->own($all);
        $text = new ForgeText();
        $open = count(array_filter($issues, static fn (Issue $issue): bool => $issue->isOpen()));
        $done = array_filter($issues, static fn (Issue $issue): bool => $issue->isDone());
        $last = [] === $done ? null : max(array_map(static fn (Issue $issue) => $issue->closed, $done));
        $lastText = match (true) {
            $open > 0 => 'open',
            null === $last => 'none',
            default => JourneyDates::short($last),
        };
        $due = $milestone->due instanceof DateTimeImmutable ? JourneyDates::short($milestone->due) : 'none';

        return '| '.implode(' | ', [$text->literal($milestone->title), $text->literal($milestone->goal), $due, $lastText, count($done).' / '.$open]).' |';
    }
}
