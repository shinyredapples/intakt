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
    public function passingOverNormalWorkAt(CapAdmission $admission, string $project, PassedOverTasks $passedOver): PassedOverTasks
    {
        return CapAdmission::PastTheCap === $admission ? $this->passingOverNormalWorkOf($project, $passedOver) : $passedOver;
    }

    // One listing passes over every normal ready task at once. A listing that came back short must not hide urgent work behind a task it could not read, so the picks themselves are passed over then, one at a time.
    public function passingOverNormalWorkOf(string $project, PassedOverTasks $passedOver): PassedOverTasks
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

        return $passedOver;
    }

    // Null when the project offers no urgent task: a normal task here is one the passing over did not reach, and a passed-over task offered again would loop for ever.
    public function nextOf(string $project, PassedOverTasks $passedOver): ?Task
    {
        $task = $this->workSource->nextWork($project, WorkerState::Free, $passedOver)->task;

        return true === $task?->isUrgent() && !$passedOver->contains($task->number) ? $task : null;
    }

    // Stops at no task, at an urgent task, and at a task already passed over, because a source that offers it again would otherwise be asked for ever.
    private function passingOverPickedNormalWorkOf(string $project, PassedOverTasks $passedOver): PassedOverTasks
    {
        while (true) {
            $task = $this->workSource->nextWork($project, WorkerState::Free, $passedOver)->task;
            if (!$task instanceof Task || $task->isUrgent() || $passedOver->contains($task->number)) {
                return $passedOver;
            }

            $passedOver = $passedOver->with($task->number);
        }
    }
}
