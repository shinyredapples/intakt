<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiGateEvidence;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\FailedCiGate;
use Intakt\Plugin\Forge\Contract\ForgeBranch;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Override;

// Reads the failed jobs' logs here and hands out only validated gate names, so no log text leaves the plugin.
final readonly class GitHubCiGateEvidence implements CiGateEvidence
{
    // Every event that runs the gates on a branch's own head: the nightly or a manual run may be the first to meet a new advisory, because a push can reuse a pull request's pass.
    private const array BRANCH_EVENTS = ['push', 'schedule', 'workflow_dispatch'];
    // The step of .github/workflows/ci.yml that runs `bin/check`, because a summary printed by any other step or job is no gate's verdict.
    private const string GATE_STEP = 'Run the gates';
    // The workflow that holds the gate step, because a pull request's head can add a workflow of its own with a step of the same name.
    private const string GATE_WORKFLOW = '.github/workflows/ci.yml';

    public function __construct(
        private GitHubCiJobs $ci,
        private GitHubJobLogs $logs,
        private CheckSummary $summary,
        private LogStamps $stamps,
        private WatchedRepositories $repositories,
    ) {
    }

    #[Override]
    public function failedGatesOnBranch(string $project, ForgeBranch $branch): array
    {
        $repository = $this->repositories->addressOf($project);

        return $this->evidenceAt($branch->head, null, $this->gatesOfFailedRuns($repository, $this->ci->runsOnBranch($repository, $branch, self::BRANCH_EVENTS)));
    }

    #[Override]
    public function failedGatesOfChange(string $project, ChangeId $change, CommitId $head): array
    {
        $repository = $this->repositories->addressOf($project);

        return $this->evidenceAt($head, $change, $this->gatesOfFailedRuns($repository, $this->ci->runsOfChange($repository, $change, $head)));
    }

    #[Override]
    public function gatePassesOfChange(string $project, ChangeId $change, CommitId $head): bool
    {
        $repository = $this->repositories->addressOf($project);
        $gateRuns = array_values(array_filter($this->ci->runsOfChange($repository, $change, $head), fn (array $run): bool => self::GATE_WORKFLOW === $this->ci->workflowPathOf($run)));

        return array_any($this->ci->newest($gateRuns), fn (array $run): bool => $this->gateStepPassedIn($repository, $run));
    }

    /**
     * @param list<array<mixed>> $runs
     *
     * @return iterable<array<mixed>, list<string>>
     */
    private function gatesOfFailedRuns(RepositoryAddress $repository, array $runs): iterable
    {
        foreach ($this->ci->newestFailed($runs) as $run) {
            yield $run => $this->failedGatesOfRun($repository, $run);
        }
    }

    /**
     * @param iterable<array<mixed>, list<string>> $gatesByRun
     *
     * @return list<FailedCiGate>
     */
    private function evidenceAt(CommitId $head, ?ChangeId $change, iterable $gatesByRun): array
    {
        $evidence = [];
        foreach ($gatesByRun as $run => $gates) {
            $origin = $this->ci->originOf($run, $change);
            foreach ($gates as $gate) {
                $evidence[] = new FailedCiGate($gate, $head, $origin);
            }
        }

        return $evidence;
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
            $gateStep = $this->failedGateStepOf($job);
            if (!$gateStep instanceof GateStepWindow) {
                continue;
            }
            $gates = [...$gates, ...$this->summary->failedGatesIn($this->logs->linesOf($repository, $this->ci->idOf($job)), $gateStep)];
        }

        return array_values(array_unique($gates));
    }

    /**
     * @param array<mixed> $job
     *
     * @throws ForgeReadFailed
     */
    private function failedGateStepOf(array $job): ?GateStepWindow
    {
        $gateStep = array_find($this->stepsOf($job), static fn (array $step): bool => self::GATE_STEP === $step['name'] && 'failure' === ($step['conclusion'] ?? null));
        if (!is_array($gateStep)) {
            return null;
        }

        $started = $gateStep['started_at'] ?? null;
        $completed = $gateStep['completed_at'] ?? null;

        return is_string($started) && is_string($completed)
            ? new GateStepWindow($this->stamps->momentOf($started), $this->stamps->momentOf($completed))
            : throw new ForgeReadFailed(sprintf('GitHub listed the failed gate step of job %d without its start or completion.', $this->ci->idOf($job)));
    }

    /**
     * @param array<mixed> $job
     *
     * @return list<array<mixed>>
     *
     * @throws ForgeReadFailed
     */
    private function stepsOf(array $job): array
    {
        $steps = $job['steps'] ?? null;
        if (!is_array($steps) || !array_is_list($steps) || !array_all($steps, static fn (mixed $step): bool => is_array($step) && is_string($step['name'] ?? null))) {
            throw new ForgeReadFailed(sprintf('GitHub listed the job %d without its steps.', $this->ci->idOf($job)));
        }

        return array_values(array_filter($steps, is_array(...)));
    }

    // A later step's failure takes nothing from the pass, because the gate step's own success is the gates' verdict.
    // Every job's steps are validated before any pass counts, so a malformed listing fails the read whatever order GitHub lists the jobs in.
    /**
     * @param array<mixed> $run
     *
     * @throws ForgeReadFailed
     */
    private function gateStepPassedIn(RepositoryAddress $repository, array $run): bool
    {
        $steps = array_merge(...array_map($this->stepsOf(...), $this->ci->jobsOfListedAttempt($repository, $run)));

        return array_any($steps, static fn (array $step): bool => self::GATE_STEP === $step['name'] && 'completed' === ($step['status'] ?? null) && 'success' === ($step['conclusion'] ?? null));
    }
}
