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

    // A listing that came back short passes over nothing more, so the normal task picked again ends the project's turn.
    public function passingOverNormalWorkOf(string $project, PassedOverTasks $passedOver): PassedOverTasks
    {
        foreach ($this->workSource->queue($project)->ready() as $task) {
            if (!$task->isUrgent()) {
                $passedOver = $passedOver->with($task->number);
            }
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
