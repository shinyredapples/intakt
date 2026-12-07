<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Plugin\WorkSource\Contract\PassedOverTasks;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\WorkerState;
use Intakt\Plugin\WorkSource\Contract\WorkSource;

// At a full review cap only urgent work may start, so the project's normal tasks are passed over in memory and its next pick is its urgent work, still through nextWork() and its checks. Passing over records no lane row and claims nothing, so a normal task keeps no place it was never given.
final readonly class UrgentWork
{
    public function __construct(
        private WorkSource $workSource,
    ) {
    }

    // Below a full cap any task may start, so nothing is passed over and the work source's own pick stands.
    public function firstPickAt(CapAdmission $admission, string $project, PassedOverTasks $passedOver): FirstPick
    {
        if (CapAdmission::PastTheCap !== $admission) {
            return new FirstPick($passedOver, $this->workSource->nextWork($project, WorkerState::Free, $passedOver)->task);
        }

        return $this->firstUrgentPickOf($project, $passedOver);
    }

    // One listing passes over every normal ready task at once. A listing that came back short must not hide urgent work behind a task it could not read, so the picks themselves are passed over then, one at a time.
    public function firstUrgentPickOf(string $project, PassedOverTasks $passedOver): FirstPick
    {
        $queue = $this->workSource->queue($project);
        if (!$queue->complete) {
            return $this->passingOverPickedNormalWorkOf($project, $passedOver);
        }

        foreach ($queue->ready() as $task) {
            if (!$task->isUrgent()) {
                $passedOver = $passedOver->with($task->number);
            }
        }

        return new FirstPick($passedOver, $this->urgentPickOf($project, $passedOver));
    }

    // After a lost claim the next pick can be a normal task no listing passed over, so it is passed over in memory like the picks of an incomplete listing instead of ending the search before the next urgent task.
    public function nextOf(string $project, PassedOverTasks $passedOver): ?Task
    {
        return $this->passingOverPickedNormalWorkOf($project, $passedOver)->task;
    }

    // Stops at no task, at an urgent task, and at a task already passed over, because a source that offers it again would otherwise be asked for ever. The urgent task that ends the search is its pick, so no second read can lose it.
    private function passingOverPickedNormalWorkOf(string $project, PassedOverTasks $passedOver): FirstPick
    {
        while (true) {
            $task = $this->workSource->nextWork($project, WorkerState::Free, $passedOver)->task;
            if (!$task instanceof Task || $passedOver->contains($task->number)) {
                return new FirstPick($passedOver, null);
            }

            if ($task->isUrgent()) {
                return new FirstPick($passedOver, $task);
            }

            $passedOver = $passedOver->with($task->number);
        }
    }

    // The complete listing already passed over every normal ready task, so its single pick stands: a normal task here is one the listing did not reach.
    private function urgentPickOf(string $project, PassedOverTasks $passedOver): ?Task
    {
        $task = $this->workSource->nextWork($project, WorkerState::Free, $passedOver)->task;

        return true === $task?->isUrgent() && !$passedOver->contains($task->number) ? $task : null;
    }
}
