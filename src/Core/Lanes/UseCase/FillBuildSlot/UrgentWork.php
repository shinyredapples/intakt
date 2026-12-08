<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Plugin\WorkSource\Contract\PassedOverTasks;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\WorkerState;
use Intakt\Plugin\WorkSource\Contract\WorkQueue;
use Intakt\Plugin\WorkSource\Contract\WorkSource;

// Past a full review cap only urgent work may start, and the source orders work on open pull requests before an urgent new task, so normal picks would hide it. Normal tasks are passed over in memory only, with no claim and no `waiting` row, so the next walk finds them where they were.
final readonly class UrgentWork
{
    public function __construct(
        private WorkSource $workSource,
        private BuildHolds $holds,
    ) {
    }

    // A complete listing passes over all its normal ready tasks at once, so one more pick reaches the urgent work. An incomplete one (a held task's pull request that could not be read) must not hide urgent work either, so the picks go on one per normal task. The search stops at no task, an urgent task or a task already passed over, because a source that offers a passed-over task again would loop for ever; the walk then refuses what is left unless it is urgent. The holds are read before the listing and before each further pick, so a pause or a drain committed during an earlier read ends the walk there.
    public function pastNormalWorkIn(Walk $walk, string $project): Walk
    {
        $passedOver = $walk->passedOverBy($project);
        $task = $walk->firstPickOf($project);
        if (!$walk->isUrgentOnly() || !$this->hidesUrgentWork($task, $passedOver)) {
            return $walk;
        }

        $this->holds->stopIfHeld();
        $queue = $this->workSource->queue($project);
        if ($queue->complete) {
            $passedOver = $this->pastTheNormalTasksOf($queue, $passedOver);
            $this->holds->stopIfHeld();
            $task = $this->workSource->nextWork($project, WorkerState::Free, $passedOver)->task;
        }

        while ($this->hidesUrgentWork($task, $passedOver)) {
            $passedOver = $passedOver->with($task->number);
            $this->holds->stopIfHeld();
            $task = $this->workSource->nextWork($project, WorkerState::Free, $passedOver)->task;
        }

        return $walk->picking($project, $task, $passedOver);
    }

    /**
     * @phpstan-assert-if-true Task $task
     */
    private function hidesUrgentWork(?Task $task, PassedOverTasks $passedOver): bool
    {
        return $task instanceof Task && !$task->isUrgent() && !$passedOver->contains($task->number);
    }

    private function pastTheNormalTasksOf(WorkQueue $queue, PassedOverTasks $passedOver): PassedOverTasks
    {
        foreach ($queue->ready() as $task) {
            if (!$task->isUrgent()) {
                $passedOver = $passedOver->with($task->number);
            }
        }

        return $passedOver;
    }
}
