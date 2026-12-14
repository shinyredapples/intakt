<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\FailedJobs;
use Intakt\Plugin\Forge\Contract\FailedJobsResult;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Domain\DecidingWorkflowRun;
use Override;

// Through the same REST reads as the CI start nudges, because both read one pull request of the project's own repository and check every answer the same way.
final readonly class GitHubFailedJobs implements FailedJobs
{
    private const array PASSED = ['success', 'neutral', 'skipped'];
    private const string CANCELLED = 'cancelled';
    private const array STATUSES = ['queued', 'in_progress', 'completed', 'waiting', 'requested', 'pending'];

    public function __construct(
        private GitHubCiJobs $listing,
        private WatchedRepositories $repositories,
        private GitHubMoments $moments,
        private GitHubCiRuns $origins,
        private GitHubCiExcerpt $excerpts,
    ) {
    }

    #[Override]
    public function countOf(string $project, ChangeId $change, CiState $ci): int
    {
        return $this->countIn($this->failedJobsOfFailedRuns($project, $change, $ci));
    }

    // Through the same reads as the count, so the excerpt comes from a job the count holds.
    #[Override]
    public function resultOf(string $project, ChangeId $change, CiState $ci): FailedJobsResult
    {
        $failed = $this->failedJobsOfFailedRuns($project, $change, $ci);

        return new FailedJobsResult($this->countIn($failed), $this->excerpts->ofFirstFailedJob($project, $change, $failed));
    }

    /**
     * @return list<array{run: array<mixed>, jobs: list<array<mixed>>}>
     */
    private function failedJobsOfFailedRuns(string $project, ChangeId $change, CiState $ci): array
    {
        $head = $ci->head;
        $repository = $this->repositories->addressOf($project);
        $runs = $this->listing->runsOfChange($repository, $change, $head);
        $deciding = $this->decidingRunOfEachOrigin($repository, $head, $runs);
        // Before the settled filter, because a newer shared run would hide a replacement of the cancel.
        foreach ($deciding as $run) {
            $this->checkLaneSaw($repository, $ci, $run);
        }
        $byWorkflowAndEvent = array_map($this->workflowAndEventRunOf(...), $runs);
        $failedRuns = array_filter($deciding, fn (array $run): bool => $this->failed($run, self::PASSED) && !DecidingWorkflowRun::isSettledFailure($this->workflowAndEventRunOf($run), $byWorkflowAndEvent));
        // After the settled filter, because a failure a newer run settled adds nothing the lane missed.
        foreach ($failedRuns as $run) {
            $this->checkLaneReadTheOrigin($repository, $ci, $run);
        }

        return array_values(array_map(fn (array $run): array => ['run' => $run, 'jobs' => $this->failedJobsOf($repository, $run, $ci->decidingState())], $failedRuns));
    }

    /**
     * @param list<array<mixed>> $runs
     *
     * @return list<array<mixed>>
     */
    private function decidingRunOfEachOrigin(RepositoryAddress $repository, CommitId $head, array $runs): array
    {
        $groups = [];
        foreach ($runs as $run) {
            $origin = $this->origins->workflowOriginOf($repository, $run);
            $groups[json_encode([$origin->name, $origin->event, $origin->change?->value], JSON_THROW_ON_ERROR)][] = ['origin' => $origin, 'run' => $run];
        }

        return array_values(array_map(fn (array $group): array => $this->decidingRunOf($head, $group), $groups));
    }

    // A run newer than the lane's read would pair its cause with unseen jobs.
    /**
     * @param array<mixed> $run
     */
    private function checkLaneSaw(RepositoryAddress $repository, CiState $ci, array $run): void
    {
        $held = $this->heldOf($repository, $ci, $run);
        $lane = new CiState($ci->head, $held);
        $refused = match (true) {
            [] === $held => false,
            // Only that very run, because any replacement means CI moved on.
            CiRunState::Cancelled === $lane->decidingState() => [CiRunState::Cancelled, $held[DecidingWorkflowRun::indexIn($lane)]->number] !== [$this->stateOf($run), $this->positive($run, 'run_number')],
            default => $this->failed($run, self::PASSED) && $lane->decidingState() !== $this->stateOf($run),
        };
        if ($refused) {
            $this->refuse($run);
        }
    }

    /**
     * @param array<mixed> $run
     *
     * @return list<CiRun>
     */
    private function heldOf(RepositoryAddress $repository, CiState $ci, array $run): array
    {
        $origin = $this->origins->workflowOriginOf($repository, $run);

        return array_values(array_filter($ci->runs, static fn (CiRun $held): bool => $held->origin->isSameAs($origin)));
    }

    // Without the pull request, so the order GitHub lists them in does not matter.
    /**
     * @param array<mixed> $run
     */
    private function workflowAndEventRunOf(array $run): CiRun
    {
        return new CiRun(new CiRunOrigin((string) $this->positive($run, 'workflow_id'), $this->text($run, 'event'), null), $this->stateOf($run), $this->createdAt($run), $this->positive($run, 'run_number'));
    }

    /**
     * @param array<mixed> $entry
     * @param list<string> $passed
     */
    private function failed(array $entry, array $passed): bool
    {
        $status = $this->text($entry, 'status');
        if (!in_array($status, self::STATUSES, true)) {
            throw new ForgeReadFailed(sprintf('GitHub answered with the unknown status "%s".', $status));
        }

        return 'completed' === $status && !in_array($this->text($entry, 'conclusion'), $passed, true);
    }

    // An unread origin only under a cancelled cause, because a failed run agrees with ci_failed.
    /**
     * @param array<mixed> $run
     */
    private function checkLaneReadTheOrigin(RepositoryAddress $repository, CiState $ci, array $run): void
    {
        if (CiRunState::Cancelled === $ci->decidingState() && [] === $this->heldOf($repository, $ci, $run)) {
            $this->refuse($run);
        }
    }

    /**
     * @param array<mixed> $run
     *
     * @return list<array<mixed>>
     */
    private function failedJobsOf(RepositoryAddress $repository, array $run, ?CiRunState $headState): array
    {
        $id = $this->positive($run, 'id');
        $jobs = $this->listing->jobsOf($repository, $id);
        // Empty means a rerun began, unless the run was cancelled before any job started.
        if ([] === $jobs) {
            return self::CANCELLED === $this->text($run, 'conclusion') ? [] : throw new ForgeReadFailed(sprintf('GitHub listed no jobs for the failed run %d.', $id));
        }
        $this->checkJobsOfTheAttempt($id, $this->positive($run, 'run_attempt'), $jobs);
        $passed = DecidingWorkflowRun::countsCancelledJobs($this->stateOf($run), $headState) ? self::PASSED : [...self::PASSED, self::CANCELLED];

        return array_values(array_filter($jobs, fn (array $job): bool => $this->failed($job, $passed)));
    }

    /**
     * @param array<mixed> $entry
     */
    private function text(array $entry, string $key): string
    {
        $value = $entry[$key] ?? null;

        return is_string($value) && '' !== $value ? $value : throw new ForgeReadFailed(sprintf('GitHub answered without "%s".', $key));
    }

    /**
     * @param non-empty-list<array{origin: CiRunOrigin, run: array<mixed>}> $group
     *
     * @return array<mixed>
     */
    private function decidingRunOf(CommitId $head, array $group): array
    {
        return $group[DecidingWorkflowRun::indexIn(new CiState($head, array_map($this->ciRunOf(...), $group)))]['run'];
    }

    /**
     * @param array<mixed> $run
     */
    private function stateOf(array $run): CiRunState
    {
        if (!$this->failed($run, self::PASSED)) {
            return 'completed' === $this->text($run, 'status') ? CiRunState::Succeeded : CiRunState::Unfinished;
        }

        return self::CANCELLED === $this->text($run, 'conclusion') ? CiRunState::Cancelled : CiRunState::Failed;
    }

    /**
     * @param array<mixed> $entry
     */
    private function positive(array $entry, string $key): int
    {
        $value = $entry[$key] ?? null;

        return is_int($value) && $value > 0 ? $value : throw new ForgeReadFailed(sprintf('GitHub answered without a positive "%s".', $key));
    }

    /**
     * @param array<mixed> $run
     */
    private function refuse(array $run): never
    {
        throw new ForgeReadFailed(sprintf('GitHub lists run %d in another state than the lane read.', $this->positive($run, 'id')));
    }

    /**
     * @param list<array<mixed>> $jobs
     */
    private function checkJobsOfTheAttempt(int $id, int $attempt, array $jobs): void
    {
        foreach ($jobs as $job) {
            if ($id !== $this->positive($job, 'run_id')) {
                throw new ForgeReadFailed(sprintf('GitHub listed a job of another run for run %d.', $id));
            }
            // A rerun started since would list its queued jobs, so the count would silently drop.
            if ($attempt !== $this->positive($job, 'run_attempt')) {
                throw new ForgeReadFailed(sprintf('GitHub listed a job of another attempt than %d for run %d.', $attempt, $id));
            }
        }
    }

    /**
     * @param array{origin: CiRunOrigin, run: array<mixed>} $entry
     */
    private function ciRunOf(array $entry): CiRun
    {
        return new CiRun($entry['origin'], $this->stateOf($entry['run']), $this->createdAt($entry['run']), $this->positive($entry['run'], 'run_number'));
    }

    /**
     * @param array<mixed> $entry
     */
    private function createdAt(array $entry): DateTimeImmutable
    {
        return $this->moments->parse($this->text($entry, 'created_at'));
    }

    /**
     * @param list<array{run: array<mixed>, jobs: list<array<mixed>>}> $failed
     */
    private function countIn(array $failed): int
    {
        return array_sum(array_map(static fn (array $entry): int => count($entry['jobs']), $failed));
    }
}
