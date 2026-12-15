<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Closure;
use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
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
        private RunBaseOfPullRequest $bases,
    ) {
    }

    #[Override]
    public function failedGatesOnBranch(string $project, ForgeBranch $branch): array
    {
        $repository = $this->repositories->addressOf($project);

        return $this->evidenceOf(
            $this->gatesOfFailedRuns($repository, $this->ci->runsOnBranch($repository, $branch, self::BRANCH_EVENTS)),
            fn (array $run, string $gate, DateTimeImmutable $failedAt): FailedCiGate => new FailedCiGate($gate, $branch->head, $this->ci->originOf($run, null), $failedAt),
        );
    }

    #[Override]
    public function failedGatesOfChange(string $project, ChangeId $change, CommitId $head): array
    {
        $repository = $this->repositories->addressOf($project);

        return $this->evidenceOf(
            $this->gatesOfFailedRuns($repository, $this->gateRunsOfChange($repository, $change, $head)),
            fn (array $run, string $gate, DateTimeImmutable $failedAt): FailedCiGate => new FailedCiGate($gate, $head, $this->ci->originOf($run, $change), $failedAt, $this->bases->testedBaseOf($repository, $run, $change)),
        );
    }

    #[Override]
    public function gatePassStartedAt(string $project, ChangeId $change, CommitId $head): ?DateTimeImmutable
    {
        $repository = $this->repositories->addressOf($project);
        $starts = array_merge(...array_map(fn (array $run): array => $this->passStartsIn($repository, $run), $this->ci->newest($this->gateRunsOfChange($repository, $change, $head))));

        return [] === $starts ? null : max($starts);
    }

    /**
     * @return list<array<mixed>>
     *
     * @throws ChangeNotFound
     * @throws ForgeReadFailed
     */
    private function gateRunsOfChange(RepositoryAddress $repository, ChangeId $change, CommitId $head): array
    {
        return array_values(array_filter($this->ci->runsOfChange($repository, $change, $head), fn (array $run): bool => self::GATE_WORKFLOW === $this->ci->workflowPathOf($run)));
    }

    /**
     * @param list<array<mixed>> $runs
     *
     * @return iterable<array<mixed>, array<string, DateTimeImmutable>>
     */
    private function gatesOfFailedRuns(RepositoryAddress $repository, array $runs): iterable
    {
        foreach ($this->ci->newestFailed($runs) as $run) {
            yield $run => $this->failedGatesOfRun($repository, $run);
        }
    }

    /**
     * @param iterable<array<mixed>, array<string, DateTimeImmutable>>       $gatesByRun
     * @param Closure(array<mixed>, string, DateTimeImmutable): FailedCiGate $failure
     *
     * @return list<FailedCiGate>
     */
    private function evidenceOf(iterable $gatesByRun, Closure $failure): array
    {
        $evidence = [];
        foreach ($gatesByRun as $run => $gates) {
            foreach ($gates as $gate => $failedAt) {
                $evidence[] = $failure($run, $gate, $failedAt);
            }
        }

        return $evidence;
    }

    // A gate failing in more than one job keeps the latest completion, so a pass compared with it follows every failure of the run.
    /**
     * @param array<mixed> $run
     *
     * @return array<string, DateTimeImmutable>
     */
    private function failedGatesOfRun(RepositoryAddress $repository, array $run): array
    {
        $gates = [];
        foreach ($this->ci->failedJobsOf($repository, $run) as $job) {
            $gateStep = $this->failedGateStepOf($job);
            if (!$gateStep instanceof GateStepWindow) {
                continue;
            }
            foreach ($this->summary->failedGatesIn($this->logs->linesOf($repository, $this->ci->idOf($job)), $gateStep) as $gate) {
                $gates[$gate] = max($gates[$gate] ?? $gateStep->endSecond(), $gateStep->endSecond());
            }
        }

        return $gates;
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

    // A later step's failure takes nothing from the pass, and every job's steps are checked first so the job order cannot hide a malformed one.
    /**
     * @param array<mixed> $run
     *
     * @return list<DateTimeImmutable>
     *
     * @throws ForgeReadFailed
     */
    private function passStartsIn(RepositoryAddress $repository, array $run): array
    {
        $steps = array_merge(...array_map($this->stepsOf(...), $this->ci->jobsOfListedAttempt($repository, $run)));
        $passes = array_filter($steps, static fn (array $step): bool => self::GATE_STEP === $step['name'] && 'completed' === ($step['status'] ?? null) && 'success' === ($step['conclusion'] ?? null));

        return array_values(array_map($this->startSecondOf(...), $passes));
    }

    /**
     * @param array<mixed> $step
     *
     * @throws ForgeReadFailed
     */
    private function startSecondOf(array $step): DateTimeImmutable
    {
        $started = $step['started_at'] ?? null;

        return is_string($started) ? $this->stamps->momentOf($started)->second() : throw new ForgeReadFailed('GitHub listed a passed gate step without its start.');
    }
}
