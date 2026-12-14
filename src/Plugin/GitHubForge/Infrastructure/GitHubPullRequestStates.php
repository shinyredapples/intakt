<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\BranchChangeState;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\PullRequestStates;
use Override;

// Through the CI start nudges' read, because it already confirms that GitHub answered with this pull request of the project's own repository.
final readonly class GitHubPullRequestStates implements PullRequestStates
{
    public function __construct(private GitHubCiStartNudges $pulls)
    {
    }

    #[Override]
    public function stateOf(string $project, ChangeId $change): ?BranchChangeState
    {
        return $this->isPullRequest($change) ? $this->pulls->stateOf($project, $change) : null;
    }

    private function isPullRequest(ChangeId $change): bool
    {
        try {
            PullRequestAddress::of($change);
        } catch (ChangeNotFound) {
            return false;
        }

        return true;
    }
}
