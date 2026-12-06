<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ForgeCredentialsRefused;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Contract\InstallationDoesNotMatchConfiguration;
use Intakt\Plugin\GitHubForge\Contract\InstallationNotReadBack;
use Intakt\Plugin\GitHubForge\Contract\InstallationTokenNotMinted;
use Intakt\Plugin\GitHubForge\Domain\RefusedCredentials;
use JsonException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

// Apart from GitHubChangeReads, because both of its listings page the same way and a page that names a next one must not end the listing early.
final readonly class PullRequestReads
{
    private const int PAGE_SIZE = 100;
    // A listing of more pages than this fails, because reading on has no end a command could wait for.
    private const int MAX_PAGES = 10;
    private const int NOT_FOUND = 404;

    public function __construct(
        private GitHubCalls $calls,
        private CheckedInstallationTokens $tokens,
        private NextLinks $nextLinks,
    ) {
    }

    /**
     * @return array<mixed>
     *
     * @throws ChangeNotFound
     * @throws ForgeRateLimited
     * @throws ForgeReadFailed
     */
    public function read(string $path, ChangeId $change): array
    {
        return $this->exchange($path, [], $change)['data'];
    }

    // Ends where the `Link` header names no next page, because a full last page is the whole listing when the forge says so.
    /**
     * @return list<mixed>
     *
     * @throws ChangeNotFound
     * @throws ForgeRateLimited
     * @throws ForgeReadFailed
     */
    public function listed(string $path, ChangeId $change): array
    {
        $items = [];

        for ($page = 1; $page <= self::MAX_PAGES; ++$page) {
            $answer = $this->exchange($path, ['per_page' => self::PAGE_SIZE, 'page' => $page], $change);

            if (!array_is_list($answer['data'])) {
                throw new ForgeReadFailed('GitHub answered a listing that is not a list.');
            }

            $items = [...$items, ...$answer['data']];

            if (!$answer['next']) {
                return $items;
            }
        }

        throw new ForgeReadFailed(sprintf('GitHub lists more than %d pages under a pull request, more than this forge reads.', self::MAX_PAGES));
    }

    /**
     * @param array<string, int> $query
     *
     * @return array{data: array<mixed>, next: bool}
     *
     * @throws ChangeNotFound
     * @throws ForgeRateLimited
     * @throws ForgeReadFailed
     */
    private function exchange(string $path, array $query, ChangeId $change): array
    {
        try {
            $response = $this->calls->asInstallation('GET', $path, ['auth_bearer' => $this->bearer(), 'query' => $query, 'headers' => ['Accept' => 'application/vnd.github+json']]);
            $status = $response->getStatusCode();
            $body = $response->getContent(false);
            $links = $response->getHeaders(false)['link'] ?? [];
        } catch (ExceptionInterface $failure) {
            throw $this->unreachable($failure::class);
        }

        if (self::NOT_FOUND === $status) {
            throw ChangeNotFound::named($change);
        }

        if ($status < 200 || $status >= 300) {
            throw new ForgeReadFailed(sprintf('GitHub answered %d to a read.', $status), previous: RefusedCredentials::STATUS === $status ? new ForgeCredentialsRefused() : null);
        }

        $target = [] === $query ? $path : $path.'?'.http_build_query($query, '', '&');

        return ['data' => $this->decoded($body), 'next' => $this->nextLinks->namesNext($links, $target)];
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

    /**
     * @return array<mixed>
     *
     * @throws ForgeReadFailed
     */
    private function decoded(string $body): array
    {
        try {
            $data = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $invalid) {
            throw new ForgeReadFailed('GitHub answered something other than JSON.', $invalid->getCode(), previous: $invalid);
        }

        return is_array($data) ? $data : throw new ForgeReadFailed('GitHub answered JSON that is not an object or a list.');
    }
}
