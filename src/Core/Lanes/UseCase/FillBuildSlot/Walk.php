<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Lanes\Contract\OpenPullRequests;
use Intakt\Plugin\WorkSource\Contract\PassedOverTasks;
use Intakt\Plugin\WorkSource\Contract\Task;

// One pass of a slot over the projects, in the order of the week's standing: each contender's first pick is asked at the start (past a full review cap, its first urgent pick), so the walk knows which projects offer urgent work before it gives the slot to anyone. Each pick keeps the passed-over tasks it was asked with, because only those tell a source that offers a passed-over task again.
final readonly class Walk
{
    /**
     * @param list<string>                       $contenders
     * @param array<int|string, ?Task>           $firstPicks
     * @param array<int|string, PassedOverTasks> $passedOver
     * @param array<int|string, CountedHold>     $heldAtTheLimit
     */
    public function __construct(
        public int $slot,
        public array $contenders,
        private array $firstPicks,
        private array $passedOver,
        private array $heldAtTheLimit,
        private CapAdmission $admission = CapAdmission::WithinTheCap,
    ) {
    }

    public function holdOf(string $project): HeadsInFlightHold
    {
        return $this->heldAtTheLimit[$project]->hold ?? HeadsInFlightHold::Admits;
    }

    // The count this walk read and decided on, a recount included, so a hold reports it also when another fill has recorded a newer one since.
    public function countOf(string $project): ?OpenPullRequests
    {
        return $this->heldAtTheLimit[$project]->counted ?? null;
    }

    // Assigned by key, so the order of the counts, which countedLast() reads, stays as the walk counted them.
    public function recounted(string $project, CountedHold $hold): self
    {
        $held = $this->heldAtTheLimit;
        $held[$project] = $hold;

        return new self($this->slot, $this->contenders, $this->firstPicks, $this->passedOver, $held);
    }

    public function countedLast(string $project): bool
    {
        return (string) array_key_last($this->heldAtTheLimit) === $project;
    }

    /**
     * @param array<int|string, CountedHold> $heldAtTheLimit
     */
    public function counted(array $heldAtTheLimit): self
    {
        return clone($this, ['heldAtTheLimit' => $heldAtTheLimit]);
    }

    public function isUrgentOnly(): bool
    {
        return CapAdmission::UrgentOnly === $this->admission;
    }

    public function refuses(Task $task): bool
    {
        return $this->isUrgentOnly() && !$task->isUrgent();
    }

    public function nextContender(): ?string
    {
        return ($this->isUrgentOnly() ? $this->urgentContenders() : $this->urgentFirst())[0] ?? null;
    }

    public function firstPickOf(string $project): ?Task
    {
        return $this->firstPicks[$project] ?? null;
    }

    public function passedOverBy(string $project): PassedOverTasks
    {
        return $this->passedOver[$project] ?? new PassedOverTasks();
    }

    // A project whose urgent task another slot took, or whose urgent task's branch another slot holds, and whose next task is not urgent must not take the slot from a project still offering urgent work.
    public function holdsUrgentWorkOfAnother(string $project, Task $task): bool
    {
        return !$task->isUrgent() && array_any($this->urgentContenders(), static fn (string $urgent): bool => $urgent !== $project);
    }

    // The project's next task replaces its pick, so a project whose next task is not urgent stops counting as urgent and waits behind the projects still offering urgent work; its claim then goes on from that task, not from the one it lost. Assigned by key, never spread: PHP turns a numeric project name into an integer key, and a spread renumbers integer keys, which would hand the pick to another project.
    public function picking(string $project, ?Task $task, PassedOverTasks $passedOver): self
    {
        $firstPicks = $this->firstPicks;
        $firstPicks[$project] = $task;
        $passed = $this->passedOver;
        $passed[$project] = $passedOver;

        return clone($this, ['firstPicks' => $firstPicks, 'passedOver' => $passed]);
    }

    // Only the projects offering urgent work can outrank an urgent task, because the others wait for it whatever their standing; any other task is checked against every contender. With no urgent contender left (a project whose first pick was normal is offered an urgent task after losing that pick), the list is empty and the urgent task is admitted without asking the standing: this is intended, urgent work wins.
    /**
     * @return list<string>
     */
    public function admitting(Task $task): array
    {
        return $task->isUrgent() ? $this->urgentContenders() : $this->contenders;
    }

    public function without(string $project): self
    {
        return clone($this, ['contenders' => array_values(array_diff($this->contenders, [$project]))]);
    }

    /**
     * @return list<string>
     */
    private function urgentContenders(): array
    {
        return array_values(array_filter($this->contenders, fn (string $project): bool => true === $this->firstPickOf($project)?->isUrgent()));
    }

    // Urgent work goes before the share order, because the design gives it the free slot first; the standing order is kept inside each group, so among urgent projects the share still decides.
    /**
     * @return list<string>
     */
    private function urgentFirst(): array
    {
        return [...$this->urgentContenders(), ...array_values(array_diff($this->contenders, $this->urgentContenders()))];
    }
}
