<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Contract\TaskBuildEnd;
use Intakt\Core\Build\Contract\TaskBuildOrder;
use Intakt\Core\Build\Contract\TaskBuilds;
use Override;

// A run that fails at the task step, or whose remote is refused, never started, because no clone and no job was made for it (docs/design/05-architecture/06-budget-and-model-planner.md, a job that cannot start never idles a slot).
final readonly class LaneBuildTask implements TaskBuilds
{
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

        return BuildStep::Task === $outcome->last && null !== $outcome->failure ? TaskBuildEnd::notStarted($outcome->failure) : TaskBuildEnd::started();
    }
}
