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
    public const array BRANCH_EVENTS = ['push', 'schedule', 'workflow_dispatch'];
    // The step of .github/workflows/ci.yml that runs `bin/check`, because a summary printed by any other step or job is no gate's verdict.
    private const string GATE_STEP = 'Run the gates';
    // The workflow that holds the gate step, because a pull request's head can add a workflow of its own with a step of the same name.
    public const string GATE_WORKFLOW = '.github/workflows/ci.yml';
    private const string FAILED = 'failure';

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

    #[Override]
    public function soleFailedGateOf(string $project, ChangeId $change, CommitId $head): ?string
    {
        $repository = $this->repositories->addressOf($project);
        $runsAtHead = $this->ci->runsAt($repository, $head);
        $gates = [];
        // Every run at the head, not the newest of each workflow and not only this pull request's, because the head's CI verdict counts every run at the commit, also one that lists only another pull request, and keeps counting a failed run after a newer run of its workflow passed.
        foreach ($runsAtHead as $run) {
            $failed = $this->gatesThatAloneFailed($repository, $run);
            if (null === $failed) {
                return null;
            }
            $gates = [...$gates, ...$failed];
        }

        $named = array_values(array_unique($gates));

        // The suites last, because most red heads are settled by their runs and need no further read.
        return 1 === count($named) && !$this->hasSuiteNoFailedRunExplains($repository, $head, $runsAtHead) ? $named[0] : null;
    }

    // A suite of a failed run agrees only by failing too, because that failure is the run's own and the gate summaries read it. A suite no run links is another app's check, and a suite that disagrees with its failed run (a pass, cancel, timeout or one still going) is a result of its own; neither can be named.
    /**
     * @param list<array<mixed>> $runsAtHead
     *
     * @throws ForgeReadFailed
     */
    private function hasSuiteNoFailedRunExplains(RepositoryAddress $repository, CommitId $head, array $runsAtHead): bool
    {
        $ofFailedRuns = array_map(static fn (array $run): mixed => $run['check_suite_id'] ?? null, array_filter($runsAtHead, fn (array $run): bool => self::FAILED === $this->conclusionOf($run)));

        return array_any($this->ci->suiteConclusionsAt($repository, $head), static fn (?string $conclusion, int $suite): bool => in_array($suite, $ofFailedRuns, true) ? self::FAILED !== $conclusion : !in_array($conclusion, [null, ...GitHubCiJobs::NO_FAILURE], true));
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

    // Empty for a run that passed or still runs, because only a finished failure needs a cause; null for a failure that is no failed gate step of the CI workflow alone, because only that step's summary names a gate.
    /**
     * @param array<mixed> $run
     *
     * @return ?list<string>
     *
     * @throws ForgeReadFailed
     */
    private function gatesThatAloneFailed(RepositoryAddress $repository, array $run): ?array
    {
        $conclusion = $this->conclusionOf($run);
        if (in_array($conclusion, [null, ...GitHubCiJobs::NO_FAILURE], true)) {
            return [];
        }
        if (self::FAILED !== $conclusion || self::GATE_WORKFLOW !== $this->ci->workflowPathOf($run)) {
            return null;
        }

        $gates = [];
        foreach ($this->ci->jobsOfListedAttempt($repository, $run) as $job) {
            $failed = $this->gatesOfJob($repository, $job);
            if (null === $failed) {
                return null;
            }
            $gates = [...$gates, ...$failed];
        }

        return [] === $gates ? null : $gates;
    }

    // Null while unfinished, because a step, job or run that still goes has no conclusion yet.
    /**
     * @param array<mixed> $entry
     *
     * @throws ForgeReadFailed
     */
    private function conclusionOf(array $entry): ?string
    {
        if ('completed' !== ($entry['status'] ?? null)) {
            return null;
        }

        $conclusion = $entry['conclusion'] ?? null;

        return is_string($conclusion) && '' !== $conclusion ? $conclusion : throw new ForgeReadFailed(sprintf('GitHub listed the completed entry %d without its conclusion.', $this->ci->idOf($entry)));
    }

    // A failure in any other step, even after a vouched summary, takes the proof away, because that step's own failure would stay unanswered.
    /**
     * @param array<mixed> $job
     *
     * @return ?list<string>
     *
     * @throws ForgeReadFailed
     */
    private function gatesOfJob(RepositoryAddress $repository, array $job): ?array
    {
        $conclusion = $this->conclusionOf($job);
        if (in_array($conclusion, GitHubCiJobs::NO_FAILURE, true)) {
            return [];
        }

        // Exactly one step that did not pass, and it the failed gate step, because the gate's summary answers for that one step only: a second gate step, a cancel or a step completed without its conclusion is a result of its own.
        $notPassed = array_values(array_filter($this->stepsOf($job), static fn (array $step): bool => !in_array($step['conclusion'] ?? null, GitHubCiJobs::NO_FAILURE, true)));
        $onlyTheGateFailed = 1 === count($notPassed) && self::GATE_STEP === $notPassed[0]['name'] && self::FAILED === ($notPassed[0]['conclusion'] ?? null);
        $gateStep = self::FAILED === $conclusion && $onlyTheGateFailed ? $this->failedGateStepOf($job) : null;
        $gates = $gateStep instanceof GateStepWindow ? $this->summary->failedGatesIn($this->logs->linesOf($repository, $this->ci->idOf($job)), $gateStep) : [];

        return [] === $gates ? null : $gates;
    }
}
