<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\FailedJobs;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Domain\DecidingWorkflowRun;
use JsonException;
use Override;

// Through the same REST reads as the CI start nudges, because both read one pull request of the project's own repository and check every answer the same way.
final readonly class GitHubFailedJobs implements FailedJobs
{
    private const array PASSED = ['success', 'neutral', 'skipped'];
    // A job a failed run cancelled (a sibling stopped by fail-fast) did not fail itself, but in a cancelled run every cancelled job counts when the cancellation, not a failure, turned the head red, because then the send-back's cause says the run was cancelled.
    private const string CANCELLED = 'cancelled';
    private const array STATUSES = ['queued', 'in_progress', 'completed', 'waiting', 'requested', 'pending'];

    public function __construct(
        private PartIssueCalls $calls,
        private WatchedRepositories $repositories,
        private GitHubMoments $moments,
        private GitHubCiRuns $origins,
    ) {
    }

    #[Override]
    public function countOf(string $project, ChangeId $change, CommitId $head): int
    {
        $repository = $this->repositories->addressOf($project);
        $number = $this->numberIn($repository, $change);
        $listed = $this->listed($repository->path().'/actions/runs', ['head_sha' => $head->hash, 'per_page' => GitHubWatchReads::PAGE_SIZE], 'workflow_runs');
        $runs = $this->runsOfPullRequest($number, $head, $listed);
        $failedRuns = array_filter($this->decidingRunOfEachOrigin($repository, $head, $runs), fn (array $run): bool => $this->failed($run, self::PASSED));
        // The watcher's fold over the whole head, because a failure elsewhere makes the send-back's cause a failed run, and then a cancelled job is no failed job.
        $cancelMadeItRed = CiRunState::Cancelled === new CiState($head, array_map(fn (array $run): CiRun => $this->ciRunOf(['origin' => $this->origins->workflowOriginOf($repository, $run), 'run' => $run]), $runs))->decidingState();

        return array_sum(array_map(fn (array $run): int => $this->failedJobsOf($repository, $run, $cancelMadeItRed), $failedRuns));
    }

    // Only a pull request of the project's own repository, because the token must not read another repository however the change's address is spelled.
    /**
     * @throws ChangeNotFound
     */
    private function numberIn(RepositoryAddress $repository, ChangeId $change): int
    {
        $address = PullRequestAddress::of($change);

        return $address->isIn($repository) ? $address->number : throw ChangeNotFound::named($change);
    }

    /**
     * @param array<string, int|string> $query
     *
     * @return list<array<mixed>>
     */
    private function listed(string $path, array $query, string $key): array
    {
        $read = $this->calls->read($path, $query);
        $answer = $this->decoded($read->body);
        $entries = $answer[$key] ?? null;
        if (!is_array($entries) || !array_is_list($entries) || !$this->listsAreArrays($read->body, $key)) {
            throw new ForgeReadFailed(sprintf('GitHub answered without a list of "%s".', $key));
        }

        // A count from the first page alone would leave failed jobs out, so a listing GitHub pages is no read.
        if ($read->hasNextPage || (is_int($answer['total_count'] ?? null) && $answer['total_count'] > count($entries))) {
            throw new ForgeReadFailed(sprintf('GitHub listed more "%s" than one page for one head.', $key));
        }

        return array_map(static fn (mixed $entry): array => is_array($entry) ? $entry : throw new ForgeReadFailed(sprintf('GitHub listed a "%s" entry that is not an object.', $key)), $entries);
    }

    /**
     * @param list<array<mixed>> $runs
     *
     * @return list<array<mixed>>
     */
    private function runsOfPullRequest(int $number, CommitId $head, array $runs): array
    {
        // Membership, not the first listed pull request, because a run of another pull request on the same head must not hide this one's failure.
        return array_values(array_filter($runs, fn (array $run): bool => strtolower($this->text($run, 'head_sha')) === $head->hash && in_array($number, $this->pullRequestsOf($run), true)));
    }

    /**
     * @param list<array<mixed>> $runs
     *
     * @return list<array<mixed>>
     */
    private function decidingRunOfEachOrigin(RepositoryAddress $repository, CommitId $head, array $runs): array
    {
        // By the watcher's origin, pull request included, because a newer run that GitHub lists first for another pull request on the same head does not replace this pull request's run in the watcher's CI state either.
        $groups = [];
        foreach ($runs as $run) {
            $origin = $this->origins->workflowOriginOf($repository, $run);
            $groups[json_encode([$origin->name, $origin->event, $origin->change?->value], JSON_THROW_ON_ERROR)][] = ['origin' => $origin, 'run' => $run];
        }

        $deciding = array_map(fn (array $group): array => $this->decidingRunOf($head, $group), $groups);
        $byWorkflowAndEvent = array_map($this->workflowAndEventRunOf(...), $runs);

        return array_values(array_filter($deciding, fn (array $run): bool => !DecidingWorkflowRun::isSettledFailure($this->workflowAndEventRunOf($run), $byWorkflowAndEvent)));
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
    private function failedJobsOf(RepositoryAddress $repository, array $run, bool $cancelMadeItRed): int
    {
        $id = $this->positive($run, 'id');
        // Only the latest attempt, because a rerun that passed must not count the jobs its earlier attempt failed.
        $jobs = $this->listed($repository->path().'/actions/runs/'.$id.'/jobs', ['filter' => 'latest', 'per_page' => GitHubWatchReads::PAGE_SIZE], 'jobs');
        $cancelled = self::CANCELLED === $this->text($run, 'conclusion');
        // A failed run has at least one job, so an empty latest listing means a rerun has begun and its jobs are not listed yet; a run cancelled before any job started has none, and that is final: its count is 0, and the send-back's cause says the run was cancelled.
        if ([] === $jobs) {
            return $cancelled ? 0 : throw new ForgeReadFailed(sprintf('GitHub listed no jobs for the failed run %d.', $id));
        }
        $this->checkJobsOfTheAttempt($id, $this->positive($run, 'run_attempt'), $jobs);

        if (!$cancelled || !$cancelMadeItRed) {
            return count(array_filter($jobs, fn (array $job): bool => $this->failed($job, [...self::PASSED, self::CANCELLED])));
        }

        // Cancelled jobs count here because the cancellation made the head red; no floor of 1, because the lane sends a head back with a count of 0 and the send-back's cause says the run was cancelled.
        return count(array_filter($jobs, fn (array $job): bool => $this->failed($job, self::PASSED)));
    }

    /**
     * @return array<mixed>
     */
    private function decoded(string $body): array
    {
        try {
            $answer = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $invalid) {
            throw new ForgeReadFailed('GitHub answered a CI read with something other than JSON.', $invalid->getCode(), previous: $invalid);
        }

        // `[]` decodes to the same empty array as `{}`, so only the answer's first character tells a listing object from a list.
        return is_array($answer) && str_starts_with(ltrim($body), '{') ? $answer : throw new ForgeReadFailed('GitHub answered a CI read with something other than an object.');
    }

    // Associative decoding turns `{"0":{}}` and `{}` into lists, so the object form is told apart on a second decode.
    private function listsAreArrays(string $body, string $key): bool
    {
        $shape = json_decode($body, false);
        $entries = is_object($shape) ? (get_object_vars($shape)[$key] ?? null) : null;

        return is_array($entries) && array_all($entries, static fn (mixed $entry): bool => !is_object($entry) || !array_key_exists('pull_requests', get_object_vars($entry)) || is_array(get_object_vars($entry)['pull_requests']));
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
     * @param array<mixed> $run
     *
     * @return list<int>
     */
    private function pullRequestsOf(array $run): array
    {
        $pulls = $run['pull_requests'] ?? null;
        if (!is_array($pulls) || !array_is_list($pulls)) {
            throw new ForgeReadFailed('GitHub listed a run without its pull requests.');
        }

        return array_map(static fn (mixed $pull): int => is_array($pull) && is_int($pull['number'] ?? null) && $pull['number'] > 0 ? $pull['number'] : throw new ForgeReadFailed('GitHub listed a pull request of a run without its number.'), $pulls);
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
            // A rerun started after the run was read would list its queued jobs as the latest attempt, so the count would silently drop.
            if ($attempt !== $this->positive($job, 'run_attempt')) {
                throw new ForgeReadFailed(sprintf('GitHub listed a job of another attempt than %d for run %d.', $attempt, $id));
            }
        }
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

    // The number orders two runs of one second, because GitHub gives creation times in whole seconds.
    /**
     * @param array{origin: CiRunOrigin, run: array<mixed>} $entry
     */
    private function ciRunOf(array $entry): CiRun
    {
        return new CiRun($entry['origin'], $this->stateOf($entry['run']), $this->createdAt($entry['run']), $this->positive($entry['run'], 'run_number'));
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
    private function createdAt(array $entry): DateTimeImmutable
    {
        return $this->moments->parse($this->text($entry, 'created_at'));
    }

    // Without the pull request, because a run that lists this one anywhere settles its older failure, whatever order GitHub lists the pull requests in.
    /**
     * @param array<mixed> $run
     */
    private function workflowAndEventRunOf(array $run): CiRun
    {
        return new CiRun(new CiRunOrigin((string) $this->positive($run, 'workflow_id'), $this->text($run, 'event'), null), $this->stateOf($run), $this->createdAt($run), $this->positive($run, 'run_number'));
    }
}
