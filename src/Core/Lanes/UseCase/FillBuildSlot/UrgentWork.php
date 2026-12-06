<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Plugin\WorkSource\Contract\PassedOverTasks;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\WorkerState;
use Intakt\Plugin\WorkSource\Contract\WorkSource;

// At a full review cap only urgent work may start, so one listing of a project's queue passes over all its normal tasks at once and the next pick is its urgent work, still through nextWork() and its checks: a full cap then costs one listing and one pick per project, not a pick and a record per task.
final readonly class UrgentWork
{
    public function __construct(
        private WorkSource $workSource,
    ) {
    }

    public function passingOverNormalWorkOf(string $project, PassedOverTasks $passedOver): PassedOverTasks
    {
        $queue = $this->workSource->queue($project);
        if (!$queue->complete) {
            return $this->passingOverNormalPicksOf($project, $passedOver);
        }

        foreach ($queue->ready() as $task) {
            if (!$task->isUrgent()) {
                $passedOver = $passedOver->with($task->number);
            }
        }

        return $passedOver;
    }

    // A listing comes back short when a held task's pull request cannot be read, which says nothing about the ready tasks, so the picks pass over the normal ones in memory only, one pick each, until the source offers urgent work, nothing, or a task already passed over.
    private function passingOverNormalPicksOf(string $project, PassedOverTasks $passedOver): PassedOverTasks
    {
        $task = $this->workSource->nextWork($project, WorkerState::Free, $passedOver)->task;
        while ($task instanceof Task && !$task->isUrgent() && !$passedOver->contains($task->number)) {
            $passedOver = $passedOver->with($task->number);
            $task = $this->workSource->nextWork($project, WorkerState::Free, $passedOver)->task;
        }

        return $passedOver;
    }

    // Null when the project offers no urgent task: a normal task here is one the listing did not hold, and a passed-over task offered again would loop for ever.
    public function nextOf(string $project, PassedOverTasks $passedOver): ?Task
    {
        $task = $this->workSource->nextWork($project, WorkerState::Free, $passedOver)->task;

        return true === $task?->isUrgent() && !$passedOver->contains($task->number) ? $task : null;
    }
}
