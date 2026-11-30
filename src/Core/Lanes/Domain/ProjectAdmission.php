<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\TaskPriority;

// Decides only between projects: the order inside a project is its work source's (plan T47), so each project competes with its next task alone.
final readonly class ProjectAdmission
{
    /**
     * @param array<array-key, int> $weeklyShares
     */
    public function __construct(
        private array $weeklyShares,
    ) {
    }

    // A project at share 0 builds nothing, so it is not even asked for a task, which would cost a forge call. The names are made strings again, because PHP turns a key such as "9" into a number.
    /**
     * @return list<string>
     */
    public function projectsThatBuild(): array
    {
        return array_map(strval(...), array_keys(array_filter($this->weeklyShares, static fn (int $share): bool => $share > 0)));
    }

    // A project with nothing to build has no candidate, so its share goes to the others without being counted.
    /**
     * @param list<Candidate>    $candidates
     * @param array<string, int> $startsThisWeek
     */
    public function first(array $candidates, array $startsThisWeek): ?Candidate
    {
        $admitted = array_values(array_filter($candidates, fn (Candidate $candidate): bool => $this->shareOf($candidate) > 0));
        usort($admitted, fn (Candidate $one, Candidate $other): int => $this->sooner($one, $other, $startsThisWeek));

        return array_first($admitted);
    }

    private function shareOf(Candidate $candidate): int
    {
        return $this->weeklyShares[$candidate->project] ?? 0;
    }

    // The starts per share point are compared cross-multiplied, so no rounding decides; equal use goes to the larger share, then to the project name, so the order never depends on the order the projects were asked in.
    /**
     * @param array<string, int> $startsThisWeek
     */
    private function sooner(Candidate $one, Candidate $other, array $startsThisWeek): int
    {
        $usedByOne = ($startsThisWeek[$one->project] ?? 0) * $this->shareOf($other);
        $usedByOther = ($startsThisWeek[$other->project] ?? 0) * $this->shareOf($one);

        $order = [$this->groupOf($one->task), $usedByOne, $this->shareOf($other)] <=> [$this->groupOf($other->task), $usedByOther, $this->shareOf($one)];

        return 0 !== $order ? $order : strcmp($one->project, $other->project);
    }

    // The groups 2 to 5 of the design's order (docs/design/05-architecture/03-choosing-work.md, step 5): work in an earlier group goes first whatever the shares, so finishing an open pull request goes before an urgent new task, and an urgent task before the share order of the rest.
    private function groupOf(Task $task): int
    {
        $urgent = TaskPriority::Urgent === $task->priority;

        return match (true) {
            null !== $task->reworkOf && $urgent => 2,
            null !== $task->reworkOf => 3,
            $urgent => 4,
            default => 5,
        };
    }
}
