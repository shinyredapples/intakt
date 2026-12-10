<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\FailedJobs;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use JsonException;
use Override;

// Through the same REST reads as the CI start nudges, because both read one pull request of the project's own repository and check every answer the same way.
final readonly class GitHubFailedJobs implements FailedJobs
{
    private const array PASSED = ['success', 'neutral', 'skipped', 'cancelled'];
    private const array STATUSES = ['queued', 'in_progress', 'completed', 'waiting', 'requested', 'pending'];

    public function __construct(
        private PartIssueCalls $calls,
        private WatchedRepositories $repositories,
        private GitHubMoments $moments,
    ) {
    }

    #[Override]
    public function countOf(string $project, ChangeId $change, CommitId $head): int
    {
        return count($this->failedJobsOf($project, $change, $head));
    }

    // The jobs as GitHub listed them, steps included, so the excerpt reads the same jobs the count counts.
    /**
     * @return list<array<mixed>>
     *
     * @throws ChangeNotFound
     * @throws ForgeReadFailed
     */
    public function failedJobsOf(string $project, ChangeId $change, CommitId $head): array
    {
        $jobs = [];
        foreach ($this->failedRunsOf($project, $change, $head) as $run) {
            $jobs = [...$jobs, ...$this->failedJobsIn($run)];
        }

        return $jobs;
    }

    /**
     * @return list<FailedRun>
     *
     * @throws ChangeNotFound
     * @throws ForgeReadFailed
     */
    public function failedRunsOf(string $project, ChangeId $change, CommitId $head): array
    {
        $repository = $this->repositories->addressOf($project);
        $number = $this->numberIn($repository, $change);
        $listed = $this->listed($repository->path().'/actions/runs', ['head_sha' => $head->hash, 'per_page' => GitHubWatchReads::PAGE_SIZE], 'workflow_runs');
        $runs = $this->runsOfPullRequest($number, $head, $listed);
        $failedRuns = array_values(array_filter($this->newestOfEachWorkflowAndEvent($runs), $this->failed(...)));

        return array_map(fn (array $run): FailedRun => new FailedRun($repository, $this->positive($run, 'id'), $this->positive($run, 'run_attempt'), $this->baseOf($run, $number)), $failedRuns);
    }

    /**
     * @return list<array<mixed>>
     *
     * @throws ForgeReadFailed
     */
    public function failedJobsIn(FailedRun $run): array
    {
        $id = $run->id;
        // Only the latest attempt, because a rerun that passed must not count the jobs its earlier attempt failed.
        $jobs = $this->listed($run->repository->path().'/actions/runs/'.$id.'/jobs', ['filter' => 'latest', 'per_page' => GitHubWatchReads::PAGE_SIZE], 'jobs');
        // A failed run has at least one job, so an empty latest listing means a rerun has begun and its jobs are not listed yet.
        if ([] === $jobs) {
            throw new ForgeReadFailed(sprintf('GitHub listed no jobs for the failed run %d.', $id));
        }
        foreach ($jobs as $job) {
            if ($id !== $this->positive($job, 'run_id')) {
                throw new ForgeReadFailed(sprintf('GitHub listed a job of another run for run %d.', $id));
            }
            // A rerun started after the run was read would list its queued jobs as the latest attempt, so the count would silently drop.
            if ($run->attempt !== $this->positive($job, 'run_attempt')) {
                throw new ForgeReadFailed(sprintf('GitHub listed a job of another attempt than %d for run %d.', $run->attempt, $id));
            }
        }

        return array_values(array_filter($jobs, $this->failed(...)));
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
     * @return array<string, array<mixed>>
     */
    private function newestOfEachWorkflowAndEvent(array $runs): array
    {
        $newest = [];
        foreach ($runs as $run) {
            // The workflow's ID is an integer, so the first colon ends it and no event name can make two keys meet.
            $key = $this->positive($run, 'workflow_id').':'.$this->text($run, 'event');
            if (!isset($newest[$key]) || $this->isNewer($run, $newest[$key])) {
                $newest[$key] = $run;
            }
        }

        return $newest;
    }

    /**
     * @param array<mixed> $entry
     */
    private function failed(array $entry): bool
    {
        $status = $this->text($entry, 'status');
        if (!in_array($status, self::STATUSES, true)) {
            throw new ForgeReadFailed(sprintf('GitHub answered with the unknown status "%s".', $status));
        }

        return 'completed' === $status && !in_array($this->text($entry, 'conclusion'), self::PASSED, true);
    }

    // Null unless every entry of this pull request names the same well-formed commit, because a base the excerpt cannot pin must not pass as one.
    /**
     * @param array<mixed> $run
     */
    private function baseOf(array $run, int $number): ?string
    {
        $bases = [];
        foreach ((array) ($run['pull_requests'] ?? []) as $pull) {
            if (is_array($pull) && $number === ($pull['number'] ?? null)) {
                $base = $pull['base'] ?? null;
                $sha = is_array($base) ? ($base['sha'] ?? null) : null;
                $bases[] = is_string($sha) && 1 === preg_match('/\A(?:[0-9a-f]{40}|[0-9a-f]{64})\z/', strtolower($sha)) ? strtolower($sha) : null;
            }
        }
        $distinct = array_values(array_unique($bases, SORT_REGULAR));

        return 1 === count($distinct) ? $distinct[0] : null;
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

    // Newest by creation, and by run number within one second, because GitHub gives creation times in whole seconds.
    /**
     * @param array<mixed> $run
     * @param array<mixed> $other
     */
    private function isNewer(array $run, array $other): bool
    {
        return [$this->createdAt($run), $this->positive($run, 'run_number')] > [$this->createdAt($other), $this->positive($other, 'run_number')];
    }

    /**
     * @param array<mixed> $entry
     */
    private function createdAt(array $entry): DateTimeImmutable
    {
        return $this->moments->parse($this->text($entry, 'created_at'));
    }
}
