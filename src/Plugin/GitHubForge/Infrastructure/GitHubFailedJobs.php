<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\FailedJobs;
use Override;

// Through the same REST reads as the CI start nudges, because both read one pull request of the project's own repository and check every answer the same way.
final readonly class GitHubFailedJobs implements FailedJobs
{
    public function __construct(
        private GitHubCiJobs $ci,
        private WatchedRepositories $repositories,
    ) {
    }

    #[Override]
    public function countOf(string $project, ChangeId $change, CommitId $head): int
    {
        $repository = $this->repositories->addressOf($project);
        $number = $this->ci->pullRequestNumberIn($repository, $change);
        // Membership, not the first listed pull request, because a run of another pull request on the same head must not hide this one's failure.
        $runs = array_filter($this->ci->runsOf($repository, $head, []), fn (array $run): bool => in_array($number, $this->ci->pullRequestsOf($run), true));

        return array_sum(array_map(fn (array $run): int => count($this->ci->failedJobsOf($repository, $run)), $this->ci->newestFailed(array_values($runs))));
    }
}
