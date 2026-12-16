<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\FailedJobs;
use Intakt\Plugin\Forge\Contract\FailedJobsResult;
use NoDiscard;
use Override;

// One listing for both answers, so the excerpt always comes from a job the count counted.
final readonly class GitHubExactHeadFailedJobs implements FailedJobs
{
    public function __construct(
        private GitHubFailedJobs $failedJobs,
        private GitHubCiExcerpt $excerpts,
        private WatchedRepositories $repositories,
    ) {
    }

    #[Override]
    public function countOf(string $project, ChangeId $change, CiState $ci): int
    {
        return $this->failedJobs->countOf($project, $change, $ci);
    }

    #[Override]
    #[NoDiscard]
    public function resultOf(string $project, ChangeId $change, CiState $ci): FailedJobsResult
    {
        $failed = $this->failedJobs->failedJobsOfChange($this->repositories->addressOf($project), $change, $ci);
        $first = array_first($failed);

        return new FailedJobsResult(count($failed), null === $first ? null : $this->excerpts->excerptOf(new FailedJobOfChange($project, $change, $ci, $first['run'], $first['job'])));
    }
}
