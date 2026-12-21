<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\MainCheckAlert;
use Intakt\Plugin\Forge\Contract\MainCheckAlerts;
use JsonException;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsAlias(MainCheckAlerts::class)]
final readonly class GitHubMainCheckAlerts implements MainCheckAlerts
{
    private const int PAGE_SIZE = 100;
    // A search of more pages than this fails, because an alert open past them would be filed a second time.
    private const int MAX_PAGES = 10;

    public function __construct(
        private PartIssueCalls $calls,
        private WatchedRepositories $repositories,
        #[Autowire(env: 'GITHUB_APP_ID')]
        private string $appId,
    ) {
    }

    // Found again on every publication instead of kept, because a create whose answer was lost still stored the issue, and its marker is what finds it.
    #[Override]
    public function publish(string $project, MainCheckAlert $alert): int
    {
        $path = $this->repositories->addressOf($project)->path().'/issues';
        $marker = $this->markerOf($project);
        $fields = ['title' => $alert->title, 'body' => $alert->body."\n\n".$marker];
        $standing = $this->standingIssue($path, $marker);

        return null === $standing ? $this->filed($path, $fields, $marker) : $this->updated($path.'/'.$standing, $standing, $fields, $marker);
    }

    // Hashed, because two projects may share a repository and a name could close the HTML comment.
    private function markerOf(string $project): string
    {
        return '<!-- intakt:slow-main-check:'.hash('sha256', $project).' -->';
    }

    /**
     * @throws ForgeReadFailed
     */
    private function standingIssue(string $path, string $marker): ?int
    {
        for ($page = 1; $page <= self::MAX_PAGES; ++$page) {
            $answer = $this->calls->read($path, ['state' => 'open', 'sort' => 'created', 'direction' => 'asc', 'per_page' => self::PAGE_SIZE, 'page' => $page]);
            $listed = $this->listIn($answer->body);
            $found = array_find($listed, fn (array $issue): bool => $this->isThisAppsAlert($issue, $marker));

            if (null !== $found) {
                return $this->numberOf($found) ?? throw new ForgeReadFailed('GitHub listed the slow-check issue without its number.');
            }

            // The Link header's word, not the page's length, ends the search, because GitHub may serve a shorter page than asked for and still have more.
            if (!$answer->hasNextPage && count($listed) < self::PAGE_SIZE) {
                return null;
            }
        }

        throw new ForgeReadFailed('GitHub lists more open issues than this forge reads for the slow-check issue.');
    }

    /**
     * @return list<array<mixed>>
     *
     * @throws ForgeReadFailed
     */
    private function listIn(string $body): array
    {
        try {
            $issues = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $invalid) {
            throw new ForgeReadFailed('GitHub listed the issues as something other than JSON.', $invalid->getCode(), previous: $invalid);
        }

        // `{}` decodes to the same empty array as `[]`, so only the answer's first character tells an empty object from an empty list.
        if (!is_array($issues) || !array_is_list($issues) || !str_starts_with(ltrim($body), '[')) {
            throw new ForgeReadFailed('GitHub answered an issue listing that is not a list.');
        }

        return array_map(static fn (mixed $issue): array => is_array($issue) ? $issue : throw new ForgeReadFailed('GitHub listed an issue that is not an object.'), $issues);
    }

    // Open, not a pull request, made through this App and carrying the marker, because anyone can copy the marker into an issue of their own and a closed alert was dealt with.
    /**
     * @param array<mixed> $issue
     */
    private function isThisAppsAlert(array $issue, string $marker): bool
    {
        $body = $issue['body'] ?? null;
        $state = $issue['state'] ?? 'open';

        return 'open' === $state && !array_key_exists('pull_request', $issue) && ThisApp::made($issue, $this->appId) && is_string($body) && str_contains($body, $marker);
    }

    /**
     * @param array<mixed> $issue
     */
    private function numberOf(array $issue): ?int
    {
        $number = $issue['number'] ?? null;

        return is_int($number) && $number > 0 ? $number : null;
    }

    /**
     * @param array{title: string, body: string} $fields
     *
     * @throws ForgeWriteFailed
     * @throws ForgeRateLimited
     */
    private function filed(string $path, array $fields, string $marker): int
    {
        try {
            $issue = $this->calls->created($path, $fields);
        } catch (WriteRefused $refused) {
            throw $refused->failure;
        }

        $number = $this->numberOf($issue) ?? throw new ForgeWriteFailed('GitHub answered the create of the slow-check issue without its number.');

        return $this->isThisAppsAlert($issue, $marker) ? $number : throw new ForgeWriteFailed(sprintf('GitHub answered the create of slow-check issue #%d without this App\'s mark or its marker.', $number));
    }

    /**
     * @param array{title: string, body: string} $fields
     *
     * @throws ForgeWriteFailed
     * @throws ForgeRateLimited
     */
    private function updated(string $url, int $standing, array $fields, string $marker): int
    {
        $issue = $this->calls->written('PATCH', $url, $fields);
        $body = $issue['body'] ?? null;

        return $this->numberOf($issue) === $standing && is_string($body) && str_contains($body, $marker) ? $standing : throw new ForgeWriteFailed(sprintf('GitHub did not keep the update of slow-check issue #%d.', $standing));
    }
}
