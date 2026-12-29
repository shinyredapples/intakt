<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Generator;
use Intakt\Plugin\Forge\Contract\ForgeCredentialsRefused;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Contract\InstallationDoesNotMatchConfiguration;
use Intakt\Plugin\GitHubForge\Contract\InstallationNotReadBack;
use Intakt\Plugin\GitHubForge\Contract\InstallationTokenNotMinted;
use Intakt\Plugin\GitHubForge\Domain\RefusedCredentials;
use SensitiveParameter;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Uri\Rfc3986\Uri;

// Inside the plugin, so no raw log leaves it: `GitHubCiExcerpt` redacts the lines it selects together as one text, `GitHubCiGateEvidence` hands out gate names and `GitHubCheckTestReports` test paths and times.
final readonly class GitHubJobLogs
{
    public const int MOST_BYTES = 8 * 1024 * 1024;
    private const float IDLE_SECONDS = 10.0;
    private const float MOST_SECONDS = 60.0;
    private const int REDIRECT = 302;
    private const int OK = 200;

    public function __construct(
        private GitHubCalls $calls,
        private CheckedInstallationTokens $tokens,
        private HttpClientInterface $downloads,
    ) {
    }

    /**
     * @return iterable<string>
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function linesOf(RepositoryAddress $repository, int $job): iterable
    {
        $address = $this->signedAddressOf($repository, $job);

        return $this->lines($address);
    }

    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    private function signedAddressOf(RepositoryAddress $repository, int $job): string
    {
        if ($job < 1) {
            throw new ForgeReadFailed(sprintf('A job log is read only for a positive job ID, not %d.', $job));
        }

        // No redirect followed, because the scoped client would carry the installation token and its retries on to the storage host the redirect names.
        $options = ['auth_bearer' => $this->bearer(), 'headers' => ['Accept' => 'application/vnd.github+json'], 'max_redirects' => 0];

        try {
            $response = $this->calls->asInstallation('GET', $repository->path().'/actions/jobs/'.$job.'/logs', $options);
            $status = $response->getStatusCode();
            $locations = $response->getHeaders(false)['location'] ?? [];
        } catch (ExceptionInterface $failure) {
            throw $this->unreachable($job, $failure::class);
        }

        if (self::REDIRECT !== $status) {
            throw new ForgeReadFailed(sprintf('GitHub answered %d instead of a redirect to the log of job %d.', $status, $job), previous: RefusedCredentials::STATUS === $status ? new ForgeCredentialsRefused() : null);
        }

        return $this->validatedDownloadAddress($locations, $job);
    }

    /**
     * @throws ForgeReadFailed
     */
    private function bearer(): string
    {
        try {
            return $this->tokens->current()->value;
        } catch (InstallationTokenNotMinted|InstallationNotReadBack|InstallationDoesNotMatchConfiguration $refused) {
            throw new ForgeReadFailed('No GitHub read of a job log: '.$refused->getMessage(), $refused->getCode(), previous: $refused);
        }
    }

    // Not chained to the client's exception, because its trace holds the request options with the bearer token.
    private function unreachable(int $job, string $failure): ForgeReadFailed
    {
        return new ForgeReadFailed(sprintf('GitHub could not be reached for the log of job %d (%s).', $job, $failure));
    }

    // Only one absolute HTTPS address without user info, because the log must not travel in the clear and the download sends no credentials of any kind.
    /**
     * @param list<string> $locations
     *
     * @throws ForgeReadFailed
     */
    private function validatedDownloadAddress(#[SensitiveParameter] array $locations, int $job): string
    {
        $address = 1 === count($locations) ? Uri::parse($locations[0]) : null;
        if (!$address instanceof Uri || 'https' !== $address->getScheme() || '' === (string) $address->getHost() || null !== $address->getUserInfo()) {
            throw new ForgeReadFailed(sprintf('GitHub redirected the log of job %d to no single HTTPS address.', $job));
        }

        return $address->toRawString();
    }

    /**
     * @return Generator<int, string>
     *
     * @throws ForgeReadFailed
     */
    private function lines(#[SensitiveParameter] string $address): Generator
    {
        // Started here, inside the cleanup scope, so a download exists only while this generator can still cancel it.
        $response = $this->download($address);

        // Cancelled however the reading ends, so a reader that stops at its excerpt leaves no download running.
        try {
            $pending = '';
            foreach ($this->chunks($response) as $chunk) {
                $pending .= $chunk;
                if (!str_contains($chunk, "\n")) {
                    continue;
                }

                $lines = explode("\n", $pending);
                $pending = array_pop($lines);
                foreach ($lines as $line) {
                    yield $line;
                }
            }

            if ('' !== $pending) {
                yield $pending;
            }
        } finally {
            $response->cancel();
        }
    }

    // Through a client of its own with options of its own, because the signed address is the download's only credential.
    /**
     * @throws ForgeReadFailed
     */
    private function download(#[SensitiveParameter] string $address): ResponseInterface
    {
        try {
            return $this->downloads->request('GET', $address, ['max_redirects' => 0, 'buffer' => false, 'timeout' => self::IDLE_SECONDS, 'max_duration' => self::MOST_SECONDS]);
        } catch (ExceptionInterface $failure) {
            throw $this->broken($failure::class);
        }
    }

    // Not chained to the client's exception and without its message, because both name the signed address.
    private function broken(string $failure): ForgeReadFailed
    {
        return new ForgeReadFailed(sprintf('The job log download broke off (%s).', $failure));
    }

    /**
     * @return Generator<int, string>
     *
     * @throws ForgeReadFailed
     */
    private function chunks(#[SensitiveParameter] ResponseInterface $response): Generator
    {
        $received = 0;

        try {
            $status = $response->getStatusCode();
            if (self::OK !== $status) {
                throw new ForgeReadFailed(sprintf('The job log download answered %d.', $status));
            }

            foreach ($this->downloads->stream($response) as $chunk) {
                $content = $chunk->getContent();
                // Counted before the chunk is kept, because a log without a length, or with a false one, must not be held past the cap.
                $received += strlen($content);
                if ($received > self::MOST_BYTES) {
                    throw new ForgeReadFailed(sprintf('The job log holds more than %d bytes.', self::MOST_BYTES));
                }

                yield $content;
            }
        } catch (ExceptionInterface $failure) {
            throw $this->broken($failure::class);
        }
    }
}
