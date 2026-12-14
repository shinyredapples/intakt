<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use DateTimeImmutable;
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
    // The workflow file that holds that step, because another workflow may name a step alike without running `bin/check`.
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
    public function gatePassesOfChange(string $project, ChangeId $change, CommitId $head): array
    {
        $repository = $this->repositories->addressOf($project);
        $starts = [];
        foreach ($this->ci->runsOfChange($repository, $change, $head) as $run) {
            if (self::GATE_WORKFLOW !== ($run['path'] ?? null)) {
                continue;
            }
            foreach ($this->ci->latestJobsOf($repository, $run) as $job) {
                $starts[] = $this->passedGateStepStartOf($job);
            }
        }

        return array_values(array_filter($starts));
    }

    // Read from the step and not the run, because a rerun of the job keeps the run's first start.
    /**
     * @param array<mixed> $job
     *
     * @throws ForgeReadFailed
     */
    private function passedGateStepStartOf(array $job): ?DateTimeImmutable
    {
        $gateStep = $this->gateStepOf($job, 'success');
        if (null === $gateStep) {
            return null;
        }

        $started = $gateStep['started_at'] ?? null;

        return is_string($started)
            ? $this->stamps->momentOf($started)->secondDown()
            : throw new ForgeReadFailed(sprintf('GitHub listed the passed gate step of job %d without its start.', $this->ci->idOf($job)));
    }

    /**
     * @param list<array<mixed>> $runs
     *
     * @return iterable<array<mixed>, list<array{string, DateTimeImmutable}>>
     */
    private function gatesOfFailedRuns(RepositoryAddress $repository, array $runs): iterable
    {
        foreach ($this->ci->newestFailed($runs) as $run) {
            yield $run => $this->failedGatesOfRun($repository, $run);
        }
    }

    /**
     * @param iterable<array<mixed>, list<array{string, DateTimeImmutable}>> $gatesByRun
     *
     * @return list<FailedCiGate>
     */
    private function evidenceAt(CommitId $head, ?ChangeId $change, iterable $gatesByRun): array
    {
        $evidence = [];
        foreach ($gatesByRun as $run => $gates) {
            $origin = $this->ci->originOf($run, $change);
            foreach ($gates as [$gate, $failedAt]) {
                $evidence[] = new FailedCiGate($gate, $head, $origin, $failedAt);
            }
        }

        return $evidence;
    }

    /**
     * @param array<mixed> $run
     *
     * @return list<array{string, DateTimeImmutable}>
     */
    private function failedGatesOfRun(RepositoryAddress $repository, array $run): array
    {
        $gates = [];
        foreach ($this->ci->failedJobsOf($repository, $run) as $job) {
            $gateStep = $this->failedGateStepOf($job);
            if (null === $gateStep) {
                continue;
            }
            [$window, $completedAt] = $gateStep;
            $gates = $this->withEarliest($gates, $this->summary->failedGatesIn($this->logs->linesOf($repository, $this->ci->idOf($job)), $window), $completedAt);
        }

        return array_values($gates);
    }

    /**
     * @param array<mixed> $job
     *
     * @return array{GateStepWindow, DateTimeImmutable}|null
     *
     * @throws ForgeReadFailed
     */
    private function failedGateStepOf(array $job): ?array
    {
        $gateStep = $this->gateStepOf($job, 'failure');
        if (null === $gateStep) {
            return null;
        }

        $started = $gateStep['started_at'] ?? null;
        $completed = $gateStep['completed_at'] ?? null;

        return is_string($started) && is_string($completed)
            ? $this->windowOf($this->stamps->momentOf($started), $this->stamps->momentOf($completed))
            : throw new ForgeReadFailed(sprintf('GitHub listed the failed gate step of job %d without its start or completion.', $this->ci->idOf($job)));
    }

    /**
     * @param array<mixed> $job
     *
     * @return array<mixed>|null
     *
     * @throws ForgeReadFailed
     */
    private function gateStepOf(array $job, string $conclusion): ?array
    {
        $steps = $job['steps'] ?? null;
        if (!is_array($steps) || !array_is_list($steps) || !array_all($steps, static fn (mixed $step): bool => is_array($step) && is_string($step['name'] ?? null))) {
            throw new ForgeReadFailed(sprintf('GitHub listed the job %d without its steps.', $this->ci->idOf($job)));
        }

        $gateStep = array_find($steps, static fn (mixed $step): bool => is_array($step) && self::GATE_STEP === $step['name'] && $conclusion === ($step['conclusion'] ?? null));

        return is_array($gateStep) ? $gateStep : null;
    }

    // With the step's completion as the failure's moment, because the summary that names the gate is printed by then.
    /**
     * @return array{GateStepWindow, DateTimeImmutable}
     */
    private function windowOf(LogMoment $started, LogMoment $completed): array
    {
        return [new GateStepWindow($started, $completed), $completed->secondUp()];
    }

    // The earliest job that names a gate, because the gate had failed by then.
    /**
     * @param array<array{string, DateTimeImmutable}> $gates
     * @param list<string>                            $named
     *
     * @return array<array{string, DateTimeImmutable}>
     */
    private function withEarliest(array $gates, array $named, DateTimeImmutable $completedAt): array
    {
        foreach ($named as $gate) {
            $earlier = $gates[$gate] ?? null;
            $gates[$gate] = null !== $earlier && $earlier[1] <= $completedAt ? $earlier : [$gate, $completedAt];
        }

        return $gates;
    }
}
