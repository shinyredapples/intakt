<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Contract\InstallationDoesNotMatchConfiguration;
use Intakt\Plugin\GitHubForge\Contract\InstallationNotReadBack;
use Intakt\Plugin\GitHubForge\Contract\InstallationTokenNotMinted;
use JsonException;
use stdClass;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

// One page of GitHub's issue listing filtered by the label, because a project has a handful of blockers at a time and the whole listing would cost a page per hundred issues on every red look.
final readonly class GitHubOpenBlockers
{
    public const string LABEL = 'blocker';
    private const int PAGE_SIZE = 100;

    public function __construct(
        private GitHubCalls $calls,
        private CheckedInstallationTokens $tokens,
    ) {
    }

    // Checked on the answer too, because the filter is GitHub's to apply and its answer is not trusted to have applied it.
    /**
     * @return list<int>
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function pullRequestsIn(RepositoryAddress $repository): array
    {
        $listed = $this->listed($repository->path().'/issues');
        // A full page may hide more on the next, and a blocker missed there would let its heads go back.
        if (count($listed) >= self::PAGE_SIZE) {
            throw new ForgeReadFailed(sprintf('GitHub lists %d or more open items marked %s, more than this forge reads.', self::PAGE_SIZE, self::LABEL));
        }

        return array_values(array_map($this->numberOf(...), array_filter($listed, $this->isOpenMarkedPullRequest(...))));
    }

    /**
     * @return list<array<mixed>>
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    private function listed(string $path): array
    {
        $options = ['auth_bearer' => $this->bearer(), 'query' => ['state' => 'open', 'labels' => self::LABEL, 'per_page' => self::PAGE_SIZE], 'headers' => ['Accept' => 'application/vnd.github+json']];

        try {
            $response = $this->calls->asInstallation('GET', $path, $options);
            $status = $response->getStatusCode();
            $body = $response->getContent(false);
        } catch (ExceptionInterface $failure) {
            throw $this->unreachable($failure::class);
        }

        if (200 !== $status) {
            throw new ForgeReadFailed(sprintf('GitHub answered %d to a read of the open %s marks.', $status, self::LABEL));
        }

        return $this->entriesOf($body);
    }

    /**
     * @return list<array<mixed>>
     *
     * @throws ForgeReadFailed
     */
    private function entriesOf(string $body): array
    {
        // Decoded as objects first, because as arrays `{}` and an object with the keys 0, 1, ... look like lists.
        try {
            $shape = json_decode($body, false, flags: JSON_THROW_ON_ERROR);
            $entries = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $invalid) {
            throw new ForgeReadFailed(sprintf('GitHub listed the open %s marks as something other than JSON.', self::LABEL), $invalid->getCode(), previous: $invalid);
        }

        if (!is_array($shape) || !is_array($entries) || !array_is_list($entries)) {
            throw new ForgeReadFailed(sprintf('GitHub answered a listing of the open %s marks that is not a list.', self::LABEL));
        }

        return array_map(static fn (mixed $entry, mixed $kind): array => $kind instanceof stdClass && is_array($entry) ? $entry : throw new ForgeReadFailed(sprintf('GitHub listed an open %s mark that is not an object.', self::LABEL)), $entries, $shape);
    }

    /**
     * @param array<mixed> $entry
     *
     * @throws ForgeReadFailed
     */
    private function isOpenMarkedPullRequest(array $entry): bool
    {
        $labels = $entry['labels'] ?? null;
        if (!is_array($labels) || !array_is_list($labels)) {
            throw new ForgeReadFailed(sprintf('GitHub listed an open %s mark without its labels.', self::LABEL));
        }

        $marked = array_any($labels, static fn (mixed $label): bool => is_array($label) && self::LABEL === ($label['name'] ?? null));

        return 'open' === ($entry['state'] ?? null) && $marked && is_array($entry['pull_request'] ?? null);
    }

    /**
     * @param array<mixed> $entry
     *
     * @throws ForgeReadFailed
     */
    private function numberOf(array $entry): int
    {
        $number = $entry['number'] ?? null;

        return is_int($number) && $number > 0 ? $number : throw new ForgeReadFailed(sprintf('GitHub listed an open %s mark without its number.', self::LABEL));
    }

    /**
     * @throws ForgeReadFailed
     */
    private function bearer(): string
    {
        try {
            return $this->tokens->current()->value;
        } catch (InstallationTokenNotMinted|InstallationNotReadBack|InstallationDoesNotMatchConfiguration $refused) {
            throw new ForgeReadFailed(sprintf('No GitHub read of the open %s marks: %s', self::LABEL, $refused->getMessage()), $refused->getCode(), previous: $refused);
        }
    }

    // Not chained to the client's exception, because its trace holds the request options with the bearer token.
    private function unreachable(string $failure): ForgeReadFailed
    {
        return new ForgeReadFailed(sprintf('GitHub could not be reached (%s).', $failure));
    }
}
