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
        $runs = $this->ci->runsOfChange($repository, $change, $head);

        return array_sum(array_map(fn (array $run): int => count($this->ci->failedJobsOf($repository, $run)), $this->ci->newestFailed($runs)));
    }
}
