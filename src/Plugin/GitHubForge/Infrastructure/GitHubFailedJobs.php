<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeCredentialsRefused;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Contract\InstallationDoesNotMatchConfiguration;
use Intakt\Plugin\GitHubForge\Contract\InstallationNotReadBack;
use Intakt\Plugin\GitHubForge\Contract\InstallationTokenNotMinted;
use Intakt\Plugin\GitHubForge\Domain\FailedJob;
use Intakt\Plugin\GitHubForge\Domain\FailedStep;
use Intakt\Plugin\GitHubForge\Domain\RunRevision;
use JsonException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

// Reads the failed jobs of a head's newest runs and a job's log under a size and time limit, because a flooded log must never be held whole.
final readonly class GitHubFailedJobs
{
    public const int LOG_BYTES = 1_048_576;
    private const int LOG_SECONDS = 30;
    private const int UNAUTHORIZED = 401;
    // Not failed, because a rerun that passed or was cancelled is no failure to report, and a skipped job did nothing.
    private const array NOT_FAILED = ['success', 'neutral', 'skipped', 'cancelled'];

    public function __construct(
        private GitHubCalls $calls,
        private CheckedInstallationTokens $tokens,
        private WatchedRepositories $repositories,
        private GitHubMoments $moments,
        private GitHubRunRevisions $revisions,
    ) {
    }

    /**
     * @return list<FailedJob>
     *
     * @throws ForgeReadFailed
     */
    public function failedOf(string $project, ChangeId $change, CommitId $head): array
    {
        $repository = $this->repositories->addressOf($project);
        $runs = $this->listed($this->read($repository->path().'/actions/runs', ['head_sha' => $head->hash, 'per_page' => GitHubWatchReads::PAGE_SIZE]), 'workflow_runs');

        $jobs = [];
        foreach ($this->failedRuns($this->newestPerWorkflow($runs, $head)) as $run) {
            $jobs = [...$jobs, ...$this->failedJobsOf($repository, $this->positive($run, 'id'), $this->revisions->of($repository, $run, $change))];
        }

        return $jobs;
    }

    /**
     * @throws ForgeReadFailed
     */
    public function logOf(string $project, FailedJob $job): string
    {
        $response = $this->request($this->repositories->addressOf($project)->path().'/actions/jobs/'.$job->id.'/logs', [], ['buffer' => false, 'max_duration' => self::LOG_SECONDS]);

        try {
            $log = '';
            foreach ($this->calls->stream($response, self::LOG_SECONDS) as $chunk) {
                $log .= $chunk->getContent();
                if (strlen($log) >= self::LOG_BYTES) {
                    $response->cancel();

                    return $this->wholeLinesOf(substr($log, 0, self::LOG_BYTES));
                }
            }
        } catch (ExceptionInterface $failure) {
            throw $this->unreachable($failure::class);
        }

        return $log;
    }

    // The line the limit cut through is dropped, because a credential cut in two leaves a fragment neither redaction nor the secret scan recognises.
    private function wholeLinesOf(string $cut): string
    {
        $ends = array_filter([strrpos($cut, "\n"), strrpos($cut, "\r")], static fn (int|false $end): bool => false !== $end);

        return [] === $ends ? '' : substr($cut, 0, max($ends) + 1);
    }

    /**
     * @param array<string, int|string> $query
     *
     * @return array<mixed>
     */
    private function read(string $path, array $query): array
    {
        $response = $this->request($path, $query, []);

        try {
            $data = json_decode($response->getContent(false), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $invalid) {
            throw new ForgeReadFailed('GitHub answered something other than JSON.', $invalid->getCode(), previous: $invalid);
        } catch (ExceptionInterface $failure) {
            throw $this->unreachable($failure::class);
        }

        return is_array($data) ? $data : throw new ForgeReadFailed('GitHub answered JSON that is not an object.');
    }

    /**
     * @param array<string, int|string> $query
     * @param array<string, mixed>      $options
     */
    private function request(string $path, array $query, array $options): ResponseInterface
    {
        try {
            $response = $this->calls->asInstallation('GET', $path, ['auth_bearer' => $this->bearer(), 'query' => $query, 'headers' => ['Accept' => 'application/vnd.github+json'], ...$options]);
            $status = $response->getStatusCode();
        } catch (ExceptionInterface $failure) {
            throw $this->unreachable($failure::class);
        }

        if ($status < 200 || $status >= 300) {
            throw new ForgeReadFailed(sprintf('GitHub answered %d to a read of a failed job.', $status), previous: self::UNAUTHORIZED === $status ? new ForgeCredentialsRefused() : null);
        }

        return $response;
    }

    /**
     * @param array<mixed> $answer
     *
     * @return list<array<mixed>>
     */
    private function listed(array $answer, string $key): array
    {
        $entries = $answer[$key] ?? null;
        if (!is_array($entries)) {
            throw new ForgeReadFailed(sprintf('GitHub answered without a list of "%s".', $key));
        }

        // A head with a second page cannot be judged from the first, so its count would be wrong.
        if (count($entries) >= GitHubWatchReads::PAGE_SIZE || (is_int($answer['total_count'] ?? null) && $answer['total_count'] > count($entries))) {
            throw new ForgeReadFailed(sprintf('GitHub listed 100 or more "%s" for one head.', $key));
        }

        return array_map(static fn (mixed $entry): array => is_array($entry) ? $entry : throw new ForgeReadFailed(sprintf('GitHub listed a "%s" entry that is not an object.', $key)), array_values($entries));
    }

    /**
     * @param list<array<mixed>> $runs
     *
     * @return list<array<mixed>>
     */
    private function newestPerWorkflow(array $runs, CommitId $head): array
    {
        $newest = [];
        foreach ($runs as $run) {
            if (strtolower($this->text($run, 'head_sha')) !== $head->hash) {
                continue;
            }

            // Per workflow, event and the pull requests the run names, so a passed rerun replaces the failure it reran, and a passed run of another pull request of the same head does not.
            $key = json_encode([$this->positive($run, 'workflow_id'), $this->text($run, 'event'), $this->pullNumbersOf($run)], JSON_THROW_ON_ERROR);
            if (!isset($newest[$key]) || $this->positive($run, 'id') > $this->positive($newest[$key], 'id')) {
                $newest[$key] = $run;
            }
        }

        return array_values($newest);
    }

    /**
     * @param array<mixed> $run
     *
     * @return list<mixed>
     */
    private function pullNumbersOf(array $run): array
    {
        $pulls = is_array($run['pull_requests'] ?? null) ? $run['pull_requests'] : [];
        $numbers = array_map(static fn (mixed $pull): mixed => is_array($pull) ? ($pull['number'] ?? null) : null, array_values($pulls));
        sort($numbers);

        return $numbers;
    }

    /**
     * @param list<array<mixed>> $runs
     *
     * @return list<array<mixed>>
     */
    private function failedRuns(array $runs): array
    {
        return array_values(array_filter($runs, $this->hasFailed(...)));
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
     * @return list<FailedJob>
     */
    private function failedJobsOf(RepositoryAddress $repository, int $run, ?RunRevision $revision): array
    {
        $jobs = $this->listed($this->read($repository->path().'/actions/runs/'.$run.'/jobs', ['filter' => 'latest', 'per_page' => GitHubWatchReads::PAGE_SIZE]), 'jobs');

        return array_values(array_map(
            fn (array $job): FailedJob => new FailedJob($this->positive($job, 'id'), $this->text($job, 'name'), $this->failedStepOf($job), $revision),
            array_filter($jobs, $this->hasFailed(...)),
        ));
    }

    /**
     * @param array<mixed> $job
     */
    private function failedStepOf(array $job): ?FailedStep
    {
        $steps = is_array($job['steps'] ?? null) ? $job['steps'] : [];
        foreach ($steps as $step) {
            if (is_array($step) && 'failure' === ($step['conclusion'] ?? null) && is_string($step['name'] ?? null)) {
                return new FailedStep($step['name'], $this->momentOf($step, 'started_at'), $this->momentOf($step, 'completed_at'));
            }
        }

        return null;
    }

    /**
     * @param array<mixed> $step
     */
    private function momentOf(array $step, string $key): ?DateTimeImmutable
    {
        $moment = $step[$key] ?? null;

        return is_string($moment) ? $this->moments->parse($moment) : null;
    }

    /**
     * @param array<mixed> $entry
     */
    private function hasFailed(array $entry): bool
    {
        return 'completed' === ($entry['status'] ?? null) && !in_array($entry['conclusion'] ?? null, self::NOT_FAILED, true);
    }

    /**
     * @param array<mixed> $entry
     */
    private function text(array $entry, string $key): string
    {
        $value = $entry[$key] ?? null;

        return is_string($value) && '' !== $value ? $value : throw new ForgeReadFailed(sprintf('GitHub answered without "%s".', $key));
    }

    private function bearer(): string
    {
        try {
            return $this->tokens->current()->value;
        } catch (InstallationTokenNotMinted $notMinted) {
            throw new ForgeReadFailed('No GitHub installation token for a read.', $notMinted->getCode(), previous: $notMinted);
        } catch (InstallationNotReadBack|InstallationDoesNotMatchConfiguration $refused) {
            throw new ForgeReadFailed('No GitHub read before the installation is confirmed: '.$refused->getMessage(), $refused->getCode(), previous: $refused);
        }
    }

    // Not chained to the client's exception, because its trace holds the request options with the bearer token.
    private function unreachable(string $failure): ForgeReadFailed
    {
        return new ForgeReadFailed(sprintf('GitHub could not be reached (%s).', $failure));
    }
}
