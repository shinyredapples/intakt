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
    ) {
    }

    #[Override]
    public function countOf(string $project, ChangeId $change, CiState $ci): int
    {
        $head = $ci->head;
        $repository = $this->repositories->addressOf($project);
        $runs = $this->listing->runsOfChange($repository, $change, $head);
        $deciding = $this->decidingRunOfEachOrigin($repository, $head, $runs);
        foreach ($deciding as $run) {
            $this->checkLaneSaw($repository, $ci, $run);
        }
        $failedRuns = array_filter($deciding, fn (array $run): bool => $this->failed($run, self::PASSED));

        return array_sum(array_map(fn (array $run): int => $this->failedJobsOf($repository, $run, $ci->decidingState()), $failedRuns));
    }

    /**
     * @param list<array<mixed>> $runs
     *
     * @return list<array<mixed>>
     */
    private function decidingRunOfEachOrigin(RepositoryAddress $repository, CommitId $head, array $runs): array
    {
        // By the watcher's origin, so the count groups runs as the watcher does.
        $groups = [];
        foreach ($runs as $run) {
            $origin = $this->origins->workflowOriginOf($repository, $run);
            $groups[json_encode([$origin->name, $origin->event, $origin->change?->value], JSON_THROW_ON_ERROR)][] = ['origin' => $origin, 'run' => $run];
        }

        $deciding = array_map(fn (array $group): array => $this->decidingRunOf($head, $group), $groups);
        $byWorkflowAndEvent = array_map($this->workflowAndEventRunOf(...), $runs);

        return array_values(array_filter($deciding, fn (array $run): bool => !DecidingWorkflowRun::isSettledFailure($this->workflowAndEventRunOf($run), $byWorkflowAndEvent)));
    }

    // A run newer than the lane's read would pair its cause with unseen jobs.
    /**
     * @param array<mixed> $run
     */
    private function checkLaneSaw(RepositoryAddress $repository, CiState $ci, array $run): void
    {
        $origin = $this->origins->workflowOriginOf($repository, $run);
        $held = array_values(array_filter($ci->runs, static fn (CiRun $held): bool => $held->origin->isSameAs($origin)));
        $failed = $this->failed($run, self::PASSED);
        $lane = new CiState($ci->head, $held);
        // An unread origin only under a cancelled cause, because a failed run agrees with ci_failed.
        $refused = match (true) {
            [] === $held => $failed && CiRunState::Cancelled === $ci->decidingState(),
            // Only that very run, because any replacement means CI moved on.
            CiRunState::Cancelled === $lane->decidingState() => [CiRunState::Cancelled, $held[DecidingWorkflowRun::indexIn($lane)]->number] !== [$this->stateOf($run), $this->positive($run, 'run_number')],
            default => $failed && $lane->decidingState() !== $this->stateOf($run),
        };
        if ($refused) {
            throw new ForgeReadFailed(sprintf('GitHub lists run %d in another state than the lane read.', $this->positive($run, 'id')));
        }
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

    /**
     * @param array<mixed> $run
     */
    private function failedJobsOf(RepositoryAddress $repository, array $run, ?CiRunState $headState): int
    {
        $id = $this->positive($run, 'id');
        $jobs = $this->listing->jobsOf($repository, $id);
        // Empty means a rerun began, unless the run was cancelled before any job started.
        if ([] === $jobs) {
            return self::CANCELLED === $this->text($run, 'conclusion') ? 0 : throw new ForgeReadFailed(sprintf('GitHub listed no jobs for the failed run %d.', $id));
        }
        $this->checkJobsOfTheAttempt($id, $this->positive($run, 'run_attempt'), $jobs);
        $passed = DecidingWorkflowRun::countsCancelledJobs($this->stateOf($run), $headState) ? self::PASSED : [...self::PASSED, self::CANCELLED];

        return count(array_filter($jobs, fn (array $job): bool => $this->failed($job, $passed)));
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

    // Without the pull request, so the order GitHub lists them in does not matter.
    /**
     * @param array<mixed> $run
     */
    private function workflowAndEventRunOf(array $run): CiRun
    {
        return new CiRun(new CiRunOrigin((string) $this->positive($run, 'workflow_id'), $this->text($run, 'event'), null), $this->stateOf($run), $this->createdAt($run), $this->positive($run, 'run_number'));
    }

    // Queued and running are one state here, because only a completed run can be counted.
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

    // The number orders two runs of one second, because GitHub gives creation times in whole seconds.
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
}
