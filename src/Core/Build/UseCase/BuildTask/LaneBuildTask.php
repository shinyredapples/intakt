<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Contract\TaskBuildEnd;
use Intakt\Core\Build\Contract\TaskBuildOrder;
use Intakt\Core\Build\Contract\TaskBuilds;
use Override;

// A run that fails at a step before its build job, whose build job is refused before it is launched, or whose remote is refused, never started, because no job was launched for it (docs/design/05-architecture/06-budget-and-model-planner.md, a job that cannot start never idles a slot).
final readonly class LaneBuildTask implements TaskBuilds
{
    private const string PARKED = 'its build job asked a question, so the task is parked until it is answered';

    public function __construct(private BuildTask $task)
    {
    }

    /**
     * @throws BuildStepNotRecorded
     */
    #[Override]
    public function build(TaskBuildOrder $order): TaskBuildEnd
    {
        try {
            $outcome = $this->task->run(new BuildTaskRequest($order->project, $order->task, $order->remote, $order->branch, $order->directory, $order->image));
        } catch (PushRemoteRefused $refused) {
            return TaskBuildEnd::notStarted($refused->getMessage());
        }

        if (null !== $outcome->failure) {
            return $outcome->jobNotLaunched || $this->beforeTheBuildJob($outcome->last) ? TaskBuildEnd::notStarted($outcome->failure) : TaskBuildEnd::unpushed($outcome->failure);
        }

        return $outcome->parked() ? TaskBuildEnd::unpushed(self::PARKED) : TaskBuildEnd::pushed();
    }

    // Read from the order of the steps, so a step added before the build job counts without a second list.
    private function beforeTheBuildJob(BuildStep $step): bool
    {
        $steps = BuildStep::cases();

        return array_search($step, $steps, true) < array_search(BuildStep::BuildJob, $steps, true);
    }
}
