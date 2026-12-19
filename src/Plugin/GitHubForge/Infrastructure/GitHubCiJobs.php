<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeBranch;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use JsonException;

// Shared by the failed-job count and the gate evidence, because both must pick the same runs of one head and the jobs of the same attempt.
final readonly class GitHubCiJobs
{
    // Conclusions that are no failure of the gates' evidence; a cancel is left out, because a cancelled run, job or suite is a failure the gates did not name.
    public const array NO_FAILURE = ['success', 'neutral', 'skipped'];
    // The failed-job count also passes a cancel, because a cancelled job holds no failure to read.
    private const array PASSED = [...self::NO_FAILURE, 'cancelled'];
    private const array STATUSES = ['queued', 'in_progress', 'completed', 'waiting', 'requested', 'pending'];
    private const array NESTED_LISTS = ['pull_requests', 'steps'];

    public function __construct(
        private PartIssueCalls $calls,
        private GitHubMoments $moments,
    ) {
    }

    // Membership, not the first listed pull request, because a run of another pull request on the same head must not hide or lend a failure.
    /**
     * @return list<array<mixed>>
     *
     * @throws ChangeNotFound
     * @throws ForgeReadFailed
     */
    public function runsOfChange(RepositoryAddress $repository, ChangeId $change, CommitId $head): array
    {
        $number = $this->pullRequestNumberIn($repository, $change);

        return array_values(array_filter($this->runsOf($repository, $head, []), fn (array $run): bool => in_array($number, $this->pullRequestsOf($run), true)));
    }

    // Every run at the head, whichever pull request it lists, because the check suites at a commit are shared by every pull request with that head.
    /**
     * @return list<array<mixed>>
     *
     * @throws ForgeReadFailed
     */
    public function runsAt(RepositoryAddress $repository, CommitId $head): array
    {
        return $this->runsOf($repository, $head, []);
    }

    // This pull request's runs and the runs that list none (a push, the nightly, a manual run), because the head's CI verdict counts those too; a run listing only other pull requests is theirs.
    /**
     * @param list<array<mixed>> $runs
     *
     * @return list<array<mixed>>
     *
     * @throws ChangeNotFound
     * @throws ForgeReadFailed
     */
    public function countedForChange(RepositoryAddress $repository, ChangeId $change, array $runs): array
    {
        $number = $this->pullRequestNumberIn($repository, $change);

        return array_values(array_filter($runs, fn (array $run): bool => [] === $this->pullRequestsOf($run) || in_array($number, $this->pullRequestsOf($run), true)));
    }

    // A suite no run at the head links is another app's check, and its failure (a cancel or a stale suite too) is one the gate summaries cannot name. Linked through every run at the head, because a suite of a run that belongs to another pull request with the same head is that run's, not another app's.
    /**
     * @param list<array<mixed>> $runsAtHead
     *
     * @throws ForgeReadFailed
     */
    public function hasFailedSuiteOutside(RepositoryAddress $repository, CommitId $head, array $runsAtHead): bool
    {
        $linked = array_map(static fn (array $run): mixed => $run['check_suite_id'] ?? null, $runsAtHead);
        $suites = $this->listed($repository->path().'/commits/'.$head->hash.'/check-suites', ['per_page' => GitHubWatchReads::PAGE_SIZE], 'check_suites');

        return array_any($suites, fn (array $suite): bool => strtolower($this->text($suite, 'head_sha')) === $head->hash
            && !in_array($this->positive($suite, 'id'), $linked, true)
            && 'completed' === $this->text($suite, 'status')
            && !in_array($this->text($suite, 'conclusion'), self::NO_FAILURE, true));
    }

    // Checked on the answer too, because the query's filter is GitHub's to apply and its answer is not trusted to have applied it.
    /**
     * @param list<string> $events
     *
     * @return list<array<mixed>>
     *
     * @throws ForgeReadFailed
     */
    public function runsOnBranch(RepositoryAddress $repository, ForgeBranch $branch, array $events): array
    {
        $listed = $this->runsOf($repository, $branch->head, ['branch' => $branch->name]);

        return array_values(array_filter($listed, fn (array $run): bool => in_array($this->text($run, 'event'), $events, true) && $branch->name === $this->text($run, 'head_branch')));
    }

    /**
     * @param list<array<mixed>> $runs
     *
     * @return list<array<mixed>>
     *
     * @throws ForgeReadFailed
     */
    public function newestFailed(array $runs): array
    {
        return array_values(array_filter($this->newestOfEachWorkflowAndEvent($runs), $this->failed(...)));
    }

    /**
     * @param list<array<mixed>> $runs
     *
     * @return list<array<mixed>>
     *
     * @throws ForgeReadFailed
     */
    public function newest(array $runs): array
    {
        return array_values($this->newestOfEachWorkflowAndEvent($runs));
    }

    /**
     * @param array<mixed> $run
     *
     * @return list<array<mixed>>
     *
     * @throws ForgeReadFailed
     */
    public function failedJobsOf(RepositoryAddress $repository, array $run): array
    {
        $jobs = $this->jobsOfListedAttempt($repository, $run);
        // A failed run has at least one job, so an empty latest listing means a rerun has begun and its jobs are not listed yet.
        if ([] === $jobs) {
            throw new ForgeReadFailed(sprintf('GitHub listed no jobs for the failed run %d.', $this->idOf($run)));
        }

        return array_values(array_filter($jobs, $this->failed(...)));
    }

    /**
     * @param array<mixed> $run
     *
     * @return list<array<mixed>>
     *
     * @throws ForgeReadFailed
     */
    public function jobsOfListedAttempt(RepositoryAddress $repository, array $run): array
    {
        $id = $this->idOf($run);
        // Only the latest attempt, because a rerun that passed must not count the jobs its earlier attempt failed.
        $jobs = $this->listed($repository->path().'/actions/runs/'.$id.'/jobs', ['filter' => 'latest', 'per_page' => GitHubWatchReads::PAGE_SIZE], 'jobs');

        return $this->ofAttempt($jobs, $id, $this->positive($run, 'run_attempt'));
    }

    // The file the run was started from, because a workflow's display name and ID say nothing about which file a head's workflow came from.
    /**
     * @param array<mixed> $run
     *
     * @throws ForgeReadFailed
     */
    public function workflowPathOf(array $run): string
    {
        return $this->text($run, 'path');
    }

    /**
     * @param array<mixed> $entry
     *
     * @throws ForgeReadFailed
     */
    public function idOf(array $entry): int
    {
        return $this->positive($entry, 'id');
    }

    // Named by the workflow's ID, as the head's CI state names it, because two workflows may share a display name.
    /**
     * @param array<mixed> $run
     *
     * @throws ForgeReadFailed
     */
    public function originOf(array $run, ?ChangeId $change): CiRunOrigin
    {
        return new CiRunOrigin((string) $this->positive($run, 'workflow_id'), $this->text($run, 'event'), $change);
    }

    // Only the latest attempt, because a rerun that passed must not count the jobs its earlier attempt failed.
    /**
     * @return list<array<mixed>>
     *
     * @throws ForgeReadFailed
     */
    public function jobsOf(RepositoryAddress $repository, int $run): array
    {
        return $this->listed($repository->path().'/actions/runs/'.$run.'/jobs', ['filter' => 'latest', 'per_page' => GitHubWatchReads::PAGE_SIZE], 'jobs');
    }

    // The first page alone, because a branch's history always pages and only its newest runs are read.
    /**
     * @param array<string, int|string> $query
     *
     * @return list<array<mixed>>
     *
     * @throws ForgeReadFailed
     */
    public function firstPageOfRuns(string $path, array $query): array
    {
        $read = $this->calls->read($path, $query);

        return $this->entriesOf($this->decoded($read->body), $read->body, 'workflow_runs');
    }

    // The jobs of one exact attempt, because a rerun started after the run was listed must not lend its jobs to the attempt asked for.
    /**
     * @return list<array<mixed>>
     *
     * @throws ForgeReadFailed
     */
    public function jobsOfAttempt(RepositoryAddress $repository, int $run, int $attempt): array
    {
        return $this->ofAttempt($this->listed($repository->path().'/actions/runs/'.$run.'/attempts/'.$attempt.'/jobs', ['per_page' => GitHubWatchReads::PAGE_SIZE], 'jobs'), $run, $attempt);
    }

    // Only a pull request of the project's own repository, because the token must not read another repository however the change's address is spelled.
    /**
     * @throws ChangeNotFound
     */
    private function pullRequestNumberIn(RepositoryAddress $repository, ChangeId $change): int
    {
        $address = PullRequestAddress::of($change);

        return $address->isIn($repository) ? $address->number : throw ChangeNotFound::named($change);
    }

    /**
     * @param array<string, string> $filter
     *
     * @return list<array<mixed>>
     *
     * @throws ForgeReadFailed
     */
    private function runsOf(RepositoryAddress $repository, CommitId $head, array $filter): array
    {
        $listed = $this->listed($repository->path().'/actions/runs', ['head_sha' => $head->hash, ...$filter, 'per_page' => GitHubWatchReads::PAGE_SIZE], 'workflow_runs');

        // A rerun or a newer push leaves other heads in the same answer, and they must not decide for this one.
        return array_values(array_filter($listed, fn (array $run): bool => strtolower($this->text($run, 'head_sha')) === $head->hash));
    }

    /**
     * @param array<mixed> $run
     *
     * @return list<int>
     *
     * @throws ForgeReadFailed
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
     * @param array<string, int|string> $query
     *
     * @return list<array<mixed>>
     *
     * @throws ForgeReadFailed
     */
    private function listed(string $path, array $query, string $key): array
    {
        $read = $this->calls->read($path, $query);
        $answer = $this->decoded($read->body);
        $entries = $this->entriesOf($answer, $read->body, $key);

        // A read from the first page alone would leave failed jobs out, so a listing GitHub pages is no read.
        if ($read->hasNextPage || (is_int($answer['total_count'] ?? null) && $answer['total_count'] > count($entries))) {
            throw new ForgeReadFailed(sprintf('GitHub listed more "%s" than one page for one head.', $key));
        }

        return $entries;
    }

    /**
     * @return array<mixed>
     *
     * @throws ForgeReadFailed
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

    /**
     * @param array<mixed> $answer
     *
     * @return list<array<mixed>>
     *
     * @throws ForgeReadFailed
     */
    private function entriesOf(array $answer, string $body, string $key): array
    {
        $entries = $answer[$key] ?? null;
        if (!is_array($entries) || !array_is_list($entries) || !$this->listsAreArrays($body, $key)) {
            throw new ForgeReadFailed(sprintf('GitHub answered without a list of "%s".', $key));
        }

        return array_map(static fn (mixed $entry): array => is_array($entry) ? $entry : throw new ForgeReadFailed(sprintf('GitHub listed a "%s" entry that is not an object.', $key)), $entries);
    }

    // Associative decoding turns `{"0":{}}` and `{}` into lists, so the object form is told apart on a second decode.
    private function listsAreArrays(string $body, string $key): bool
    {
        $shape = json_decode($body, false);
        $entries = is_object($shape) ? (get_object_vars($shape)[$key] ?? null) : null;

        return is_array($entries) && array_all($entries, static fn (mixed $entry): bool => !is_object($entry) || array_all(self::NESTED_LISTS, static fn (string $list): bool => !array_key_exists($list, get_object_vars($entry)) || is_array(get_object_vars($entry)[$list])));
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

    /**
     * @param list<array<mixed>> $runs
     *
     * @return array<string, array<mixed>>
     *
     * @throws ForgeReadFailed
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
     *
     * @throws ForgeReadFailed
     */
    private function positive(array $entry, string $key): int
    {
        $value = $entry[$key] ?? null;

        return is_int($value) && $value > 0 ? $value : throw new ForgeReadFailed(sprintf('GitHub answered without a positive "%s".', $key));
    }

    /**
     * @param list<array<mixed>> $jobs
     *
     * @return list<array<mixed>>
     *
     * @throws ForgeReadFailed
     */
    private function ofAttempt(array $jobs, int $id, int $attempt): array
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

        return $jobs;
    }

    // Newest by creation, and by run number within one second, because GitHub gives creation times in whole seconds.
    /**
     * @param array<mixed> $run
     * @param array<mixed> $other
     *
     * @throws ForgeReadFailed
     */
    private function isNewer(array $run, array $other): bool
    {
        return [$this->createdAt($run), $this->positive($run, 'run_number')] > [$this->createdAt($other), $this->positive($other, 'run_number')];
    }

    /**
     * @param array<mixed> $entry
     *
     * @throws ForgeReadFailed
     */
    private function createdAt(array $entry): DateTimeImmutable
    {
        return $this->moments->parse($this->text($entry, 'created_at'));
    }

    /**
     * @param array<mixed> $entry
     *
     * @throws ForgeReadFailed
     */
    private function failed(array $entry): bool
    {
        $status = $this->text($entry, 'status');
        if (!in_array($status, self::STATUSES, true)) {
            throw new ForgeReadFailed(sprintf('GitHub answered with the unknown status "%s".', $status));
        }

        return 'completed' === $status && !in_array($this->text($entry, 'conclusion'), self::PASSED, true);
    }
}
