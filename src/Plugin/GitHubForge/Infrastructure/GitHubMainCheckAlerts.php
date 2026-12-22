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
    // A search of more reads than this fails, because an alert listed past them would be filed a second time.
    private const int MAX_READS = 10;
    // The search asks for this label, because every state of every issue of a repository would not fit in those reads.
    private const string LABEL = 'intakt:slow-main-check';

    public function __construct(
        private PartIssueCalls $calls,
        private WatchedRepositories $repositories,
        private GitHubMoments $moments,
        #[Autowire(env: 'GITHUB_APP_ID')]
        private string $appId,
    ) {
    }

    // The recorded issue first, because a person can take its label off; then the search, because a create whose answer was lost was never recorded.
    #[Override]
    public function publish(string $project, MainCheckAlert $alert, ?int $recorded): int
    {
        $path = $this->repositories->addressOf($project)->path().'/issues';
        $marker = $this->markerOf($project);
        $fields = ['title' => $alert->title, 'body' => $alert->body."\n\n".$marker];
        $standing = $this->recordedAlert($path, $recorded, $marker) ?? $this->standingIssue($path, $marker);

        // The label goes into the create alone, because an update that named labels would drop the ones a person added.
        return null === $standing ? $this->filed($path, $fields + ['labels' => [self::LABEL]], $marker) : $this->updated($path.'/'.$standing, $standing, $fields);
    }

    // Hashed, because two projects may share a repository and a name could close the HTML comment.
    private function markerOf(string $project): string
    {
        return '<!-- intakt:slow-main-check:'.hash('sha256', $project).' -->';
    }

    // Only an issue that is certainly gone falls through to the search, because any other failed read may hide the open alert.
    /**
     * @throws ForgeReadFailed
     */
    private function recordedAlert(string $path, ?int $recorded, string $marker): ?int
    {
        if (null === $recorded) {
            return null;
        }

        try {
            $body = $this->calls->readInPlace($path.'/'.$recorded, [])->body;
        } catch (ForgeReadFailed $failure) {
            return $failure->getPrevious() instanceof IssueNotThere ? null : throw $failure;
        }

        $issue = $this->entryOf($this->decoded($body));

        if ($this->numberOf($issue) !== $recorded) {
            throw new ForgeReadFailed(sprintf('GitHub answered the read of slow-check issue #%d with another issue.', $recorded));
        }

        return $this->isThisAppsAlert($issue, $marker) ? $recorded : null;
    }

    /**
     * @throws ForgeReadFailed
     */
    private function standingIssue(string $path, string $marker): ?int
    {
        $from = [];

        for ($read = 1; $read <= self::MAX_READS; ++$read) {
            // From a moment on and never by page number, because an issue that leaves the list between two reads moves the rest up a place, and the next page would skip the alert; every state, so closing one takes none out.
            $answer = $this->calls->read($path, ['state' => 'all', 'labels' => self::LABEL, 'sort' => 'updated', 'direction' => 'asc', 'per_page' => self::PAGE_SIZE] + $from);
            $listed = $this->listIn($answer->body);
            $found = array_find($listed, fn (array $issue): bool => $this->isThisAppsAlert($issue, $marker));

            if (null !== $found) {
                return $this->numberOf($found);
            }

            // The Link header's word, not the page's length, ends the search, because GitHub may serve a shorter page than asked for and still have more, or a full last page.
            if (!$answer->hasNextPage) {
                return null;
            }

            $from = ['since' => $this->nextStart($listed, $from['since'] ?? '')];
        }

        throw new ForgeReadFailed('GitHub lists more issues under the slow-check label than this forge reads.');
    }

    /**
     * @return list<array<mixed>>
     *
     * @throws ForgeReadFailed
     */
    private function listIn(string $body): array
    {
        $issues = $this->decoded($body);

        // `{}` decodes to the same empty array as `[]`, so only the answer's first character tells an empty object from an empty list.
        if (!is_array($issues) || !array_is_list($issues) || !str_starts_with(ltrim($body), '[')) {
            throw new ForgeReadFailed('GitHub answered an issue listing that is not a list.');
        }

        return array_map($this->entryOf(...), $issues);
    }

    /**
     * @throws ForgeReadFailed
     */
    private function decoded(string $body): mixed
    {
        try {
            return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $invalid) {
            throw new ForgeReadFailed('GitHub answered a read of the issues with something other than JSON.', $invalid->getCode(), previous: $invalid);
        }
    }

    /**
     * @return array<mixed>
     *
     * @throws ForgeReadFailed
     */
    private function entryOf(mixed $issue): array
    {
        return is_array($issue) && $this->tellsWhoseItIs($issue) ? $issue : throw new ForgeReadFailed('GitHub answered an issue without the number, state, body or App that tell whose it is.');
    }

    // Checked on every entry, because one read as someone else's for lack of a field would let a second alert be filed while the first is open.
    /**
     * @param array<mixed> $issue
     */
    private function tellsWhoseItIs(array $issue): bool
    {
        if (null === $this->numberOf($issue) || !in_array($issue['state'] ?? null, ['open', 'closed'], true)) {
            return false;
        }

        if (!array_key_exists('body', $issue) || !array_key_exists('performed_via_github_app', $issue)) {
            return false;
        }

        $app = $issue['performed_via_github_app'];

        return (null === $issue['body'] || is_string($issue['body'])) && (null === $app || (is_array($app) && is_int($app['id'] ?? null)));
    }

    // Open, not a pull request, made through this App and carrying the marker, because anyone can copy the marker into an issue of their own and a closed alert was dealt with.
    /**
     * @param array<mixed> $issue
     */
    private function isThisAppsAlert(array $issue, string $marker): bool
    {
        $body = $issue['body'] ?? null;

        return 'open' === ($issue['state'] ?? null) && !array_key_exists('pull_request', $issue) && ThisApp::made($issue, $this->appId) && is_string($body) && str_contains($body, $marker);
    }

    /**
     * @param array<mixed> $issue
     */
    private function numberOf(array $issue): ?int
    {
        $number = $issue['number'] ?? null;

        return is_int($number) && $number > 0 ? $number : null;
    }

    // A second before the last issue listed, because `updated_at` counts whole seconds and the alert may share that one; an update only moves an issue later, so no unread one falls behind this moment.
    /**
     * @param list<array<mixed>> $listed
     *
     * @throws ForgeReadFailed
     */
    private function nextStart(array $listed, string $before): string
    {
        $updated = array_last($listed)['updated_at'] ?? null;
        $next = $this->moments->parse(is_string($updated) ? $updated : '')->modify('-1 second')->format('Y-m-d\TH:i:s\Z');

        return $next > $before ? $next : throw new ForgeReadFailed('GitHub lists more slow-check issues updated within one second than one read holds.');
    }

    /**
     * @param array{title: string, body: string, labels: list<string>} $fields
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
    private function updated(string $url, int $standing, array $fields): int
    {
        $issue = $this->calls->written('PATCH', $url, $fields);

        // Open too, because an alert closed since the lookup would count as reported while no open issue names the slow run.
        if ($this->numberOf($issue) !== $standing || 'open' !== ($issue['state'] ?? null) || ($issue['body'] ?? null) !== $fields['body']) {
            throw new ForgeWriteFailed(sprintf('GitHub did not keep the update of slow-check issue #%d.', $standing));
        }

        return $standing;
    }
}
