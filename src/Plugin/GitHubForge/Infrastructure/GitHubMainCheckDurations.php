<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\MainCheckDuration;
use Intakt\Plugin\Forge\Contract\MainCheckDurations;
use Intakt\Plugin\Forge\Contract\MainCiRun;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Override;

// The runs of the workflow that holds the gates, on main's own events or the pull request's, because a run of the other kind or another workflow's job of the same name says nothing about the check asked for.
final readonly class GitHubMainCheckDurations implements MainCheckDurations
{
    // Only this job of .github/workflows/ci.yml, because it runs `bin/check` under the time limit the status watches.
    private const string JOB = 'check';
    // As many as the status shows, so the watcher lists nothing it would not report.
    private const int RUNS = 10;
    private const string CHANGE_EVENT = 'pull_request';

    public function __construct(
        private GitHubCiJobs $ci,
        private WatchedRepositories $repositories,
        private GitHubMoments $moments,
        private BudgetReserve $reserve,
    ) {
    }

    // Checked on the answer too, because the query's filters are GitHub's to apply and its answer is not trusted to have applied them.
    #[Override]
    public function completedRunsOn(string $project, string $branch): array
    {
        if (null === $this->repositories->nameOf($project)) {
            return [];
        }

        $path = $this->repositories->addressOf($project)->path().'/actions/workflows/'.basename(GitHubCiGateEvidence::GATE_WORKFLOW).'/runs';
        $listed = $this->ci->firstPageOfRuns($path, ['branch' => $branch, 'status' => 'completed', 'per_page' => self::RUNS]);

        return array_values(array_map($this->runOf(...), array_filter($listed, fn (array $run): bool => $this->isCompletedOn($run, $branch))));
    }

    // Through the read the gate evidence of a pull request uses, so a run counts for the pull request by the same rule; held back below the reserve, because one listing per open pull request would spend what the heads need.
    #[Override]
    public function completedRunsOfChange(string $project, OpenChange $change): array
    {
        if (null === $this->repositories->nameOf($project)) {
            return [];
        }

        $this->reserve->admitInformational();

        $listed = $this->ci->runsOfChange($this->repositories->addressOf($project), $change->id, $change->head);

        return array_values(array_map($this->runOf(...), array_filter($listed, $this->isCompletedForChange(...))));
    }

    // Every job's name read as text, because a check job without a readable name would otherwise record the attempt for good as one without a check.
    #[Override]
    public function checkOf(string $project, MainCiRun $run): ?MainCheckDuration
    {
        $checks = array_values(array_filter($this->ci->jobsOfAttempt($this->repositories->addressOf($project), $run->id, $run->attempt), fn (array $job): bool => self::JOB === $this->text($job, 'name')));

        if (count($checks) > 1) {
            throw new ForgeReadFailed(sprintf('GitHub listed more than one "%s" job for attempt %d of run %d.', self::JOB, $run->attempt, $run->id));
        }

        return [] === $checks ? null : $this->durationOf($checks[0]);
    }

    /**
     * @param array<mixed> $run
     *
     * @throws ForgeReadFailed
     */
    private function runOf(array $run): MainCiRun
    {
        $attempt = $run['run_attempt'] ?? null;

        return new MainCiRun($this->ci->idOf($run), is_int($attempt) && $attempt > 0 ? $attempt : throw new ForgeReadFailed('GitHub answered without a positive "run_attempt".'));
    }

    /**
     * @param array<mixed> $run
     *
     * @throws ForgeReadFailed
     */
    private function isCompletedOn(array $run, string $branch): bool
    {
        return 'completed' === $this->text($run, 'status')
            && $branch === $this->text($run, 'head_branch')
            && in_array($this->text($run, 'event'), GitHubCiGateEvidence::BRANCH_EVENTS, true)
            && GitHubCiGateEvidence::GATE_WORKFLOW === $this->ci->workflowPathOf($run);
    }

    // Only the pull request's own event, because .github/workflows/ci.yml runs on a push to main alone, and a run another event started for the same commit is main's.
    /**
     * @param array<mixed> $run
     *
     * @throws ForgeReadFailed
     */
    private function isCompletedForChange(array $run): bool
    {
        return 'completed' === $this->text($run, 'status')
            && self::CHANGE_EVENT === $this->text($run, 'event')
            && GitHubCiGateEvidence::GATE_WORKFLOW === $this->ci->workflowPathOf($run);
    }

    /**
     * @param array<mixed> $entry
     *
     * @throws ForgeReadFailed
     */
    private function text(array $entry, string $key): string
    {
        $value = $entry[$key] ?? null;

        return is_string($value) && '' !== $value ? $value : throw new ForgeReadFailed(sprintf('GitHub answered without "%s".', $key));
    }

    // Null for a skipped job, because its start and end are the moment GitHub decided not to run it, and a zero would read as a fast check.
    /**
     * @param array<mixed> $job
     *
     * @throws ForgeReadFailed
     */
    private function durationOf(array $job): ?MainCheckDuration
    {
        if ('completed' !== $this->text($job, 'status')) {
            throw new ForgeReadFailed(sprintf('GitHub listed the "%s" job of a completed run as not completed.', self::JOB));
        }

        if ('skipped' === $this->text($job, 'conclusion')) {
            return null;
        }

        $started = $this->moments->parse($this->text($job, 'started_at'));
        $completed = $this->moments->parse($this->text($job, 'completed_at'));

        return $completed >= $started ? new MainCheckDuration($completed, $completed->getTimestamp() - $started->getTimestamp()) : throw new ForgeReadFailed(sprintf('GitHub listed the "%s" job as completed before it started.', self::JOB));
    }
}
