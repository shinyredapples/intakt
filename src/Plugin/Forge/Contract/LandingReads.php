<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// Fresh reads with no listing or cache, because the landing must see the task, the pull request and main as they stand right before it merges (docs/design/05-architecture/08-merge.md).
interface LandingReads
{
    /**
     * @throws ChangeNotFound
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function pullRequestOf(string $project, ChangeId $change): LandingPullRequest;

    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function taskOf(string $project, int $number): LandingTask;

    // The repository's default branch, because that is the main a head lands on.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function mainOf(string $project): BranchTip;
}
