<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiGateEvidence;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\FailedCiGate;
use Intakt\Plugin\Forge\Contract\ForgeBranch;
use Override;

// Reads the failed jobs' logs here and hands out only validated gate names, so no log text leaves the plugin.
final readonly class GitHubCiGateEvidence implements CiGateEvidence
{
    // Every event that runs the gates on a branch's own head: the nightly or a manual run may be the first to meet a new advisory, because a push can reuse a pull request's pass.
    private const array BRANCH_EVENTS = ['push', 'schedule', 'workflow_dispatch'];
    // The step of .github/workflows/ci.yml that runs `bin/check`, because a summary printed by any other step or job is no gate's verdict.
    private const string GATE_STEP = 'Run the gates';

    public function __construct(
        private GitHubCiJobs $ci,
        private GitHubJobLogs $logs,
        private CheckSummary $summary,
        private WatchedRepositories $repositories,
    ) {
    }

    #[Override]
    public function failedGatesOnBranch(string $project, ForgeBranch $branch): array
    {
        $repository = $this->repositories->addressOf($project);
        $listed = $this->ci->runsOf($repository, $branch->head, ['branch' => $branch->name]);
        $runs = array_values(array_filter($listed, fn (array $run): bool => $this->ci->ranOn($run, $branch->name, self::BRANCH_EVENTS)));
        $failed = array_map(fn (array $run): array => [$this->ci->originOf($run, null), $this->failedGatesOfRun($repository, $run)], $this->ci->newestFailed($runs));

        return $this->evidenceAt($branch->head, $failed);
    }

    #[Override]
    public function failedGatesOfChange(string $project, ChangeId $change, CommitId $head): array
    {
        $repository = $this->repositories->addressOf($project);
        $number = $this->ci->pullRequestNumberIn($repository, $change);
        // Membership, not the first listed pull request, because a run of another pull request on the same head must not hide or lend a failure.
        $runs = array_values(array_filter($this->ci->runsOf($repository, $head, []), fn (array $run): bool => in_array($number, $this->ci->pullRequestsOf($run), true)));
        $failed = array_map(fn (array $run): array => [$this->ci->originOf($run, $change), $this->failedGatesOfRun($repository, $run)], $this->ci->newestFailed($runs));

        return $this->evidenceAt($head, $failed);
    }

    /**
     * @param array<mixed> $run
     *
     * @return list<string>
     */
    private function failedGatesOfRun(RepositoryAddress $repository, array $run): array
    {
        $gates = [];
        foreach ($this->ci->failedJobsOf($repository, $run) as $job) {
            if (!$this->ci->failedStep($job, self::GATE_STEP)) {
                continue;
            }
            $gates = [...$gates, ...$this->summary->failedGatesIn($this->logs->linesOf($repository, $this->ci->idOf($job)))];
        }

        return array_values(array_unique($gates));
    }

    /**
     * @param list<array{CiRunOrigin, list<string>}> $failed
     *
     * @return list<FailedCiGate>
     */
    private function evidenceAt(CommitId $head, array $failed): array
    {
        $evidence = [];
        foreach ($failed as [$origin, $gates]) {
            foreach ($gates as $gate) {
                $evidence[] = new FailedCiGate($gate, $head, $origin);
            }
        }

        return $evidence;
    }
}
