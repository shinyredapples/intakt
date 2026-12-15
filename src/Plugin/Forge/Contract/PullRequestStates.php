<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// Apart from CiStartNudges, because a review stops for a merged or closed pull request whether or not the forge starts CI from its events.
interface PullRequestStates
{
    // Null when the change names no pull request (a local branch), because only a pull request can be merged or closed under a review.
    /**
     * @throws ChangeNotFound
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function stateOf(string $project, ChangeId $change): ?BranchChangeState;
}
