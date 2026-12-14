<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use Psr\Log\LoggerInterface;

// The one decision on which states stop a review before its diff is read, so the watcher's read before its start transaction and the round start's own read stop and log alike.
final readonly class ClosedPullRequestStop
{
    public function __construct(
        private PullRequestStates $pullRequests,
        private LoggerInterface $logger,
    ) {
    }

    // True when the pull request was read open, false when the change names no pull request; a merged or closed one has nothing left to review, and its verdict would stand on a head nobody acts on.
    /**
     * @throws PullRequestClosed
     * @throws ChangeNotFound
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function readOpen(string $project, ChangeId $change, CommitId $head): bool
    {
        $state = $this->pullRequests->stateOf($project, $change);
        if (!$state instanceof BranchChangeState) {
            return false;
        }

        if (BranchChangeState::Open === $state) {
            return true;
        }

        $this->logger->info('The pull request {change} of {project} is {state}, so its review at {head} stops before its diff is read.', ['change' => $change->value, 'project' => $project, 'state' => $state->value, 'head' => $head->hash]);

        throw PullRequestClosed::before($change, $state);
    }
}
