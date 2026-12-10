<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Contract\InstallationDoesNotMatchConfiguration;
use Intakt\Plugin\GitHubForge\Contract\InstallationNotReadBack;
use Intakt\Plugin\GitHubForge\Contract\InstallationTokenNotMinted;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Uri\Rfc3986\Uri;

// Line by line under size and time limits, so a flooded log is never held whole (docs/design/05-architecture/14-threat-model.md#ci-log-excerpts).
final readonly class GitHubJobLogs
{
    // Because a long job's log up to its failed step fits, while a larger one would hold the lane, so it gives the count instead.
    public const int MAX_BYTES = 16 * 1024 * 1024;
    // A longer line is no failure a builder can read, and would be held whole while it is put together.
    public const int MAX_LINE_BYTES = 64 * 1024;
    private const float SECONDS = 30.0;
    private const int REDIRECT = 302;
    private const int OK = 200;

    public function __construct(
        private GitHubCalls $calls,
        private CheckedInstallationTokens $tokens,
        private WatchedRepositories $repositories,
    ) {
    }

    // Nothing is asked before the first line is wanted, so a job without a failed step costs no download.
    /**
     * @return iterable<string>
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function linesOf(string $project, int $job): iterable
    {
        $address = $this->downloadAddress($project, $job);
        $response = $this->download($address);

        try {
            yield from $this->linesIn($response);
        } finally {
            // The excerpt stops reading after its last line, so the rest of the log is never downloaded.
            $response->cancel();
        }
    }

    // Follows no redirect itself, because the client would send the installation's token on to the storage host.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    private function downloadAddress(string $project, int $job): string
    {
        $path = $this->repositories->addressOf($project)->path().'/actions/jobs/'.$job.'/logs';
        $options = ['auth_bearer' => $this->bearer(), 'headers' => ['Accept' => 'application/vnd.github+json'], 'max_redirects' => 0, 'timeout' => self::SECONDS, 'max_duration' => self::SECONDS];

        try {
            $response = $this->calls->asInstallation('GET', $path, $options);
            $status = $response->getStatusCode();
            $location = $response->getHeaders(false)['location'][0] ?? null;
        } catch (ExceptionInterface $failure) {
            throw $this->unreachable($failure::class);
        }

        if (self::REDIRECT !== $status) {
            throw new ForgeReadFailed(sprintf('GitHub answered %d to the log read of job %d.', $status, $job));
        }

        $address = is_string($location) ? Uri::parse($location) : null;

        // Only plain https, because the download carries no token and must not be sent in the clear or with credentials GitHub put in the address.
        return $address instanceof Uri && 'https' === $address->getScheme() && null === $address->getUserInfo()
            ? $address->toString()
            : throw new ForgeReadFailed(sprintf('GitHub sent the log of job %d to an address this forge does not download from.', $job));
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
    private function unreachable(string $failure): ForgeReadFailed
    {
        return new ForgeReadFailed(sprintf('GitHub could not be reached for a job log (%s).', $failure));
    }

    /**
     * @throws ForgeReadFailed
     */
    private function download(string $address): ResponseInterface
    {
        try {
            return $this->calls->download($address, ['max_redirects' => 0, 'timeout' => self::SECONDS, 'max_duration' => self::SECONDS, 'buffer' => false]);
        } catch (ExceptionInterface $failure) {
            throw $this->unreachable($failure::class);
        }
    }

    /**
     * @return iterable<string>
     *
     * @throws ForgeReadFailed
     */
    private function linesIn(ResponseInterface $response): iterable
    {
        $read = 0;
        $rest = '';

        try {
            if (self::OK !== $response->getStatusCode()) {
                throw new ForgeReadFailed(sprintf('The job log download answered %d.', $response->getStatusCode()));
            }

            foreach ($this->calls->chunksOf($response) as $chunk) {
                $bytes = $chunk->getContent();
                $read += strlen($bytes);
                if ($read > self::MAX_BYTES) {
                    throw new ForgeReadFailed(sprintf('The job log is longer than %d bytes.', self::MAX_BYTES));
                }

                $lines = explode("\n", $rest.$bytes);
                $rest = array_pop($lines);
                foreach ([...$lines, $rest] as $line) {
                    $this->refuseALongLine($line);
                }

                yield from $lines;
            }
        } catch (ExceptionInterface $failure) {
            throw $this->unreachable($failure::class);
        }

        if ('' !== $rest) {
            yield $rest;
        }
    }

    /**
     * @throws ForgeReadFailed
     */
    private function refuseALongLine(string $line): void
    {
        if (strlen($line) > self::MAX_LINE_BYTES) {
            throw new ForgeReadFailed(sprintf('The job log has a line longer than %d bytes.', self::MAX_LINE_BYTES));
        }
    }
}
