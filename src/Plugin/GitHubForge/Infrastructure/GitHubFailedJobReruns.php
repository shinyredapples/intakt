<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\FailedCiRun;
use Intakt\Plugin\Forge\Contract\FailedJobReruns;
use Intakt\Plugin\Forge\Contract\ForgeCredentialsRefused;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Contract\InstallationDoesNotMatchConfiguration;
use Intakt\Plugin\GitHubForge\Contract\InstallationNotReadBack;
use Intakt\Plugin\GitHubForge\Contract\InstallationTokenNotMinted;
use Override;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

// Only runs of the project's own repository, because the path is built from the watched repository and a run id of digits, so no answer of the forge can point the write elsewhere.
final readonly class GitHubFailedJobReruns implements FailedJobReruns
{
    private const int CREATED = 201;
    private const int UNAUTHORIZED = 401;

    public function __construct(
        private GitHubCalls $calls,
        private CheckedInstallationTokens $tokens,
        private WatchedRepositories $repositories,
    ) {
    }

    #[Override]
    public function rerunFailedJobsOf(string $project, FailedCiRun $run): void
    {
        if (1 !== preg_match('/\A[1-9]\d*\z/', $run->id)) {
            throw new ForgeWriteFailed(sprintf('No GitHub rerun of the run "%s", which is no run id.', $run->id));
        }

        $status = $this->sent($this->repositories->addressOf($project)->path().'/actions/runs/'.$run->id.'/rerun-failed-jobs');
        if (self::CREATED !== $status) {
            throw new ForgeWriteFailed(sprintf('GitHub answered %d to the rerun of the failed jobs of run %s.', $status, $run->id), previous: self::UNAUTHORIZED === $status ? new ForgeCredentialsRefused() : null);
        }
    }

    // Never retried, because GitHub can start the rerun and still answer 502, and a second request would start the jobs again.
    /**
     * @throws ForgeWriteFailed
     * @throws ForgeRateLimited
     */
    private function sent(string $path): int
    {
        try {
            return $this->calls->asInstallation('POST', $path, ['auth_bearer' => $this->bearer(), 'headers' => ['Accept' => 'application/vnd.github+json'], 'max_retries' => 0])->getStatusCode();
        } catch (ExceptionInterface $failure) {
            throw $this->unreachable($failure::class);
        }
    }

    /**
     * @throws ForgeWriteFailed
     */
    private function bearer(): string
    {
        try {
            return $this->tokens->current()->value;
        } catch (InstallationTokenNotMinted|InstallationNotReadBack|InstallationDoesNotMatchConfiguration $refused) {
            throw new ForgeWriteFailed('No GitHub rerun: '.$refused->getMessage(), $refused->getCode(), previous: $refused);
        }
    }

    // Not chained to the client's exception, because its trace holds the request options with the bearer token.
    private function unreachable(string $failure): ForgeWriteFailed
    {
        return new ForgeWriteFailed(sprintf('GitHub could not be reached for a rerun (%s).', $failure));
    }
}
