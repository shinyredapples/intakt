<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\RunBuildJob;

use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Build\Contract\BuildBrief;
use Intakt\Core\Build\Contract\HandOff;
use Intakt\Core\Build\Domain\TaskSoFar;
use Intakt\Core\Job\Contract\JobId;

final readonly class BuildJob
{
    public function __construct(
        public string $project,
        // A build clone made from the project's mirror, so the job sees main and the task's branch and no other branch.
        public string $clone,
        public string $branch,
        public BuildBrief $brief,
        // The planner's choice, so the model comes from the project's tier map, never from the caller.
        public Tier $tier,
        public string $image,
        // None by default, because a job started by hand with intakt:build:run belongs to no run of a task.
        public TaskSoFar $earlier = new TaskSoFar(0, 0),
        // Held by the job's proxy, never by the job; none for a job started by hand, because nothing there checks what comes back for it.
        public ?AccountLogin $login = null,
        // The head an earlier session of the same run pushed, because the branch is no longer where the run found it.
        public ?string $pushedHead = null,
    ) {
    }

    public function continuing(?HandOff $handOff): self
    {
        return clone($this, ['brief' => $this->brief->continuing($handOff)]);
    }

    public function continuedBy(AccountLogin $login, ?HandOff $handOff): self
    {
        return clone($this->continuing($handOff), ['login' => $login]);
    }

    // With the login of another account, because its provider may serve the project through another tier.
    public function onTier(Tier $tier): self
    {
        return clone($this, ['tier' => $tier]);
    }

    // What the stopped session spent counts as earlier work of the task, because its row is recorded only once the whole step ends.
    public function after(BuildJobOutcome $stopped, int $seconds): self
    {
        return clone($this, ['pushedHead' => $stopped->pushedHead, 'earlier' => $this->earlier->plus($seconds, $stopped->usage?->usage?->total() ?? 0)]);
    }

    // Length-prefixed, so no project and branch pair names another pair's job; one id per pair, so the runner refuses a second build of a branch while one runs.
    public function jobId(): JobId
    {
        return new JobId('build-'.substr(hash('sha256', strlen($this->project).':'.$this->project.$this->branch), 0, 40));
    }
}
