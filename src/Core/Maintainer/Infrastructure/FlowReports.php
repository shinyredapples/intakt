<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\ParkedQuestions;
use Intakt\Core\Build\Contract\ParkedTask;
use Intakt\Core\Maintainer\Contract\Holder;
use Intakt\Core\Maintainer\Domain\FlowReport;
use Intakt\Core\Review\Contract\LatestRoundStatus;
use Intakt\Core\Review\Contract\ReviewStatus;
use Intakt\Plugin\WorkSource\Contract\OpenTask;
use Intakt\Plugin\WorkSource\Contract\OpenWork;
use Intakt\Plugin\WorkSource\Contract\TaskChange;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use NoDiscard;
use Symfony\Component\Clock\ClockInterface;

// One home for reading a project's flow report, because the console command and the weekly review must count the same figures.
final readonly class FlowReports
{
    public function __construct(
        private WorkSource $workSource,
        private ParkedQuestions $parked,
        private LatestRoundStatus $rounds,
        private ClockInterface $clock,
    ) {
    }

    // Null when the open work could not be read in full, because a report of part of it would count wrong figures.
    #[NoDiscard('a report that is not read shows nothing')]
    public function of(string $project): ?FlowReport
    {
        $work = $this->workSource->openWork($project);
        if (!$work instanceof OpenWork) {
            return null;
        }

        return FlowReport::of($work, $this->holdersOf($project, $work), DateTimeImmutable::createFromInterface($this->clock->now()));
    }

    // A task that waits on both is listed once, on a person, because the people on its pull request act first.
    /**
     * @return array<int, Holder>
     */
    private function holdersOf(string $project, OpenWork $work): array
    {
        $holders = array_fill_keys(array_map(static fn (ParkedTask $task): int => $task->number, $this->parked->tasksOf($project)), Holder::Session);
        foreach ($work->tasks as $task) {
            if ($this->waitsOnAPerson($project, $task)) {
                $holders[$task->number] = Holder::Person;
            }
        }

        return $holders;
    }

    private function waitsOnAPerson(string $project, OpenTask $task): bool
    {
        return array_any($task->changes, fn (TaskChange $change): bool => ReviewStatus::WaitingOnYou === $this->rounds->of($project, $change->address));
    }
}
