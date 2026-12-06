<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Plugin\WorkSource\Contract\PassedOverTasks;
use Intakt\Plugin\WorkSource\Contract\Task;

// One pass of a slot over the projects: each contender's first pick is asked once, at the start, so the walk knows which projects offer urgent work before it gives the slot to anyone.
final readonly class Walk
{
    /**
     * @param list<string>                       $contenders in the order of the week's standing
     * @param array<int|string, ?Task>           $firstPicks
     * @param array<int|string, PassedOverTasks> $passedOver what each first pick was asked with
     */
    public function __construct(
        public int $slot,
        public array $contenders,
        private array $firstPicks,
        private array $passedOver,
    ) {
    }

    // Urgent work goes before the share order, and among projects offering it the standing still decides.
    /**
     * @return list<string>
     */
    public function urgentFirst(): array
    {
        return [...$this->urgentContenders(), ...array_values(array_diff($this->contenders, $this->urgentContenders()))];
    }

    public function firstPickOf(string $project): ?Task
    {
        return $this->firstPicks[$project] ?? null;
    }

    public function passedOverBy(string $project): PassedOverTasks
    {
        return $this->passedOver[$project] ?? new PassedOverTasks();
    }

    // A project whose urgent task another slot took and whose next task is not urgent must not take the slot from a project still offering urgent work.
    public function holdsUrgentWorkOfAnother(string $project, Task $task): bool
    {
        return !$task->isUrgent() && array_any($this->urgentContenders(), static fn (string $urgent): bool => $urgent !== $project);
    }

    // An urgent task is admitted when its project is furthest behind among the projects offering urgent work; any other task among every contender.
    /**
     * @return list<string>
     */
    public function admitting(Task $task): array
    {
        return $task->isUrgent() ? $this->urgentContenders() : $this->contenders;
    }

    public function without(string $project): self
    {
        return new self($this->slot, array_values(array_diff($this->contenders, [$project])), $this->firstPicks, $this->passedOver);
    }

    /**
     * @return list<string>
     */
    private function urgentContenders(): array
    {
        return array_values(array_filter($this->contenders, fn (string $project): bool => true === $this->firstPickOf($project)?->isUrgent()));
    }
}
