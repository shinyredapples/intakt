<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Contract\PullRequestHead;
use Intakt\Core\Build\Domain\HoldReason;
use Intakt\Plugin\GitHubForge\Contract\ListedIssue;

final readonly class BuildTaskOutcome
{
    // $last is the failed step, a parked task's build job, or the final step (pull request, or a rework's push), because the run stops at the first failure or question.
    public function __construct(
        public BuildStep $last,
        public ?string $failure,
        public ?ListedIssue $task,
        // Only for a rework whose build job left the head unchanged and named a change outside it, because that head waits instead of failing.
        public ?HoldReason $hold = null,
        // The head a hold belongs to, because a session a limit stopped can have moved the pull request past the head the rework was decided for.
        public ?PullRequestHead $pullRequestHead = null,
    ) {
    }

    public function failed(): bool
    {
        return null !== $this->failure;
    }

    // Without a failure at the build job, because only a stored question stops a run early without one, and a rework's final step is the push.
    public function parked(): bool
    {
        return !$this->failed() && BuildStep::BuildJob === $this->last;
    }

    /**
     * @return list<BuildStep>
     */
    public function passedSteps(): array
    {
        $steps = BuildStep::cases();
        $upToLast = array_slice($steps, 0, (int) array_search($this->last, $steps, true) + 1);

        return $this->failed() || $this->parked() ? array_slice($upToLast, 0, -1) : $upToLast;
    }
}
