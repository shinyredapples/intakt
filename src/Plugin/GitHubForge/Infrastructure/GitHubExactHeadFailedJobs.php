<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\FailedCiRun;
use Intakt\Plugin\Forge\Contract\FailedJobs;
use Intakt\Plugin\Forge\Contract\FailedJobsResult;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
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
    #[NoDiscard]
    public function resultOf(string $project, ChangeId $change, CiState $ci): FailedJobsResult
    {
        $failed = $this->failedJobsOfChange($project, $change, $ci);
        $first = array_first($failed);

        return new FailedJobsResult(
            count($failed),
            null === $first ? null : $this->excerpts->excerptOf(new FailedJobOfChange($project, $change, $ci, $first['run'], $first['job'])),
            $this->runsOf($failed),
        );
    }

    /**
     * @return list<array{run: array<mixed>, job: array<mixed>}>
     */
    private function failedJobsOfChange(string $project, ChangeId $change, CiState $ci): array
    {
        return $this->failedJobs->failedJobsOfChange($this->repositories->addressOf($project), $change, $ci);
    }

    // The attempt the jobs were listed for, because GitHubFailedJobs refused any job of another attempt.
    /**
     * @param list<array{run: array<mixed>, job: array<mixed>}> $failed
     *
     * @return list<FailedCiRun>
     */
    private function runsOf(array $failed): array
    {
        $runs = [];
        foreach ($failed as ['run' => $run]) {
            $id = $run['id'] ?? null;
            $attempt = $run['run_attempt'] ?? null;
            if (!is_int($id) || !is_int($attempt)) {
                throw new ForgeReadFailed('GitHub answered a failed run without its id or attempt.');
            }
            $runs[$id] = new FailedCiRun((string) $id, $attempt);
        }

        return array_values($runs);
    }
}
