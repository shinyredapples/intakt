<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use JsonException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// From the pull request's issue events, because the label alone says nothing of who applied it, and only Intakt's own mark orders anything (docs/design/05-architecture/04-labels.md).
final readonly class GitHubBlockerLabelings
{
    private const int PAGE_SIZE = 100;
    private const int MAX_PAGES = 30;
    private const string LABELED = 'labeled';
    private const string UNLABELED = 'unlabeled';

    public function __construct(
        private PartIssueCalls $calls,
        #[Autowire(env: 'GITHUB_APP_ID')]
        private string $appId,
    ) {
    }

    // The latest `labeled` event decides unless an `unlabeled` one follows it, because a person can remove Intakt's mark and apply it again by hand, and that later label is theirs. No App id configured means no mark of Intakt's can be told apart, so nothing counts.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function lastAppliedByIntakt(RepositoryAddress $repository, int $number): bool
    {
        if (1 !== preg_match('/\A\d+\z/', trim($this->appId))) {
            return false;
        }

        $current = null;
        $path = $repository->path().'/issues/'.$number.'/events';
        for ($page = 1; $page <= self::MAX_PAGES; ++$page) {
            $read = $this->calls->readInPlace($path, ['per_page' => self::PAGE_SIZE, 'page' => $page]);
            $current = array_reduce($this->eventsOf($read->body), $this->markAfter(...), $current);

            // Only the `Link` header ends the scan, because a page can come back short and still name a next one.
            if (!$read->hasNextPage) {
                return null !== $current && ThisApp::made($current, trim($this->appId));
            }
        }

        throw new ForgeReadFailed(sprintf('Pull request #%d holds more events than this forge reads.', $number));
    }

    /**
     * @return list<array<mixed>>
     *
     * @throws ForgeReadFailed
     */
    private function eventsOf(string $answer): array
    {
        try {
            $events = json_decode($answer, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $invalid) {
            throw new ForgeReadFailed('GitHub listed the events of a pull request as something other than JSON.', $invalid->getCode(), previous: $invalid);
        }

        // `{}` decodes to the same empty array as `[]`, so only the answer's first character tells an empty object from an empty list.
        if (!is_array($events) || !array_is_list($events) || !str_starts_with(ltrim($answer), '[')) {
            throw new ForgeReadFailed('GitHub answered an event listing that is not a list.');
        }

        return array_map($this->readableEvent(...), $events);
    }

    // A string `event` key is only possible in a decoded JSON object, so it tells an object from a list. An entry without it fails the read, because skipping it could leave an earlier mark of Intakt's in force in a history that is unreadable.
    /**
     * @return array<mixed>
     *
     * @throws ForgeReadFailed
     */
    private function readableEvent(mixed $event): array
    {
        if (!is_array($event) || !is_string($event['event'] ?? null)) {
            throw new ForgeReadFailed('GitHub listed an event that is not an object with its kind.');
        }

        return $event;
    }

    // The labeling that put the mark on last, or null once it is taken off, because a removal ends the provenance of every earlier mark. A labeling event without a readable label fails the read, because skipping it could leave an earlier mark of Intakt's in force for a label someone else applied.
    /**
     * @param array<mixed>|null $current
     * @param array<mixed>      $event
     *
     * @return array<mixed>|null
     *
     * @throws ForgeReadFailed
     */
    private function markAfter(?array $current, array $event): ?array
    {
        $kind = $event['event'] ?? null;
        if (!in_array($kind, [self::LABELED, self::UNLABELED], true)) {
            return $current;
        }

        $label = $event['label'] ?? null;
        $name = is_array($label) ? ($label['name'] ?? null) : null;
        if (!is_string($name)) {
            throw new ForgeReadFailed('GitHub listed a labeling event without its label.');
        }
        if (GitHubOpenBlockers::LABEL !== $name) {
            return $current;
        }

        return self::LABELED === $kind ? $event : null;
    }
}
