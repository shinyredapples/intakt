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
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(MainCheckAlerts::class)]
final readonly class GitHubMainCheckAlerts implements MainCheckAlerts
{
    private const int PAGE_SIZE = 100;
    // A search of more reads than this fails, because an alert listed past them would be filed a second time.
    private const int MAX_READS = 10;
    // For people who filter the issues, never for the search, because GitHub leaves the label out when the installation may not set one.
    private const string LABEL = 'intakt:slow-main-check';

    public function __construct(
        private PartIssueCalls $calls,
        private WatchedRepositories $repositories,
        private GitHubMoments $moments,
        private OwnIssues $own,
        private LoggerInterface $logger,
    ) {
    }

    // The recorded issue first, because one read tells whether it still stands; then the search, because a create whose answer was lost was never recorded.
    #[Override]
    public function publish(string $project, MainCheckAlert $alert, ?int $recorded): int
    {
        $path = $this->repositories->addressOf($project)->path().'/issues';
        $marker = $this->markerOf($project);
        $fields = ['title' => $alert->title, 'body' => $alert->body."\n\n".$marker];
        $own = new OwnAlert($this->own->author(), $marker);
        $standing = $this->recordedAlert($path, $recorded, $own) ?? $this->standingIssue($path, $own);

        // The label goes into the create alone, because an update that named labels would drop the ones a person added.
        return null === $standing ? $this->filed($path, $fields + ['labels' => [self::LABEL]]) : $this->updated($path.'/'.$standing, $standing, $fields);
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
    private function recordedAlert(string $path, ?int $recorded, OwnAlert $own): ?int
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

        return $own->is($issue) ? $recorded : null;
    }

    /**
     * @throws ForgeReadFailed
     */
    private function standingIssue(string $path, OwnAlert $own): ?int
    {
        $from = [];

        for ($read = 1; $read <= self::MAX_READS; ++$read) {
            // From a moment on and never by page number, because an issue that leaves the list between two reads moves the rest up a place, and the next page would skip the alert. By this App's own issues and not by a label, which GitHub leaves out of a create the installation may not label.
            $answer = $this->calls->read($path, ['state' => 'open', 'creator' => $own->author, 'sort' => 'updated', 'direction' => 'asc', 'per_page' => self::PAGE_SIZE] + $from);
            $listed = $this->listIn($answer->body);
            $found = array_find($listed, $own->is(...));

            if (null !== $found) {
                return $this->numberOf($found);
            }

            // The Link header's word, not the page's length, ends the search, because GitHub may serve a shorter page than asked for and still have more, or a full last page.
            if (!$answer->hasNextPage) {
                return null;
            }

            $from = ['since' => $this->nextStart($listed, $from['since'] ?? '')];
        }

        throw new ForgeReadFailed('GitHub lists more open issues of this App than this forge reads.');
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
        return is_array($issue) && $this->tellsWhoseItIs($issue) ? $issue : throw new ForgeReadFailed('GitHub answered an issue without the number, state, body or author that tell whose it is.');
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

        if (!array_key_exists('body', $issue) || !array_key_exists('user', $issue)) {
            return false;
        }

        $author = $issue['user'];

        // No author is accepted, because GitHub answers none for a deleted account, which is never this App's.
        return (null === $issue['body'] || is_string($issue['body'])) && (null === $author || (is_array($author) && is_string($author['login'] ?? null)));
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

        return $next > $before ? $next : throw new ForgeReadFailed('GitHub lists more issues of this App updated within one second than one read holds.');
    }

    /**
     * @param array{title: string, body: string, labels: list<string>} $fields
     *
     * @throws ForgeWriteFailed
     * @throws ForgeRateLimited
     */
    private function filed(string $path, array $fields): int
    {
        try {
            $issue = $this->calls->created($path, $fields);
        } catch (WriteRefused $refused) {
            throw $refused->failure;
        }

        $number = $this->numberOf($issue) ?? throw new ForgeWriteFailed('GitHub answered the create of the slow-check issue without its number.');

        if (!$this->hasLabel($issue)) {
            $this->logger->warning('GitHub filed slow-check issue #{issue} without the label {label}, because the App installation may not write issues.', ['issue' => $number, 'label' => self::LABEL]);
        }

        // Whatever else the answer lacks, because the issue exists, and a failure here would file it again on every tick (#5813).
        return $number;
    }

    /**
     * @param array<mixed> $issue
     */
    private function hasLabel(array $issue): bool
    {
        $labels = $issue['labels'] ?? null;

        return is_array($labels) && in_array(self::LABEL, array_column($labels, 'name'), true);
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
