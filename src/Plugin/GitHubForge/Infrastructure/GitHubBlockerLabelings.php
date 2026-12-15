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

    public function __construct(
        private PartIssueCalls $calls,
        #[Autowire(env: 'GITHUB_APP_ID')]
        private string $appId,
    ) {
    }

    // The latest `labeled` event decides, because a person can remove Intakt's mark and apply it again by hand, and that later label is theirs. No App id configured means no mark of Intakt's can be told apart, so nothing counts.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function lastAppliedByIntakt(RepositoryAddress $repository, int $number): bool
    {
        if (1 !== preg_match('/\A\d+\z/', trim($this->appId))) {
            return false;
        }

        $latest = null;
        $path = $repository->path().'/issues/'.$number.'/events';
        for ($page = 1; $page <= self::MAX_PAGES; ++$page) {
            $read = $this->calls->readInPlace($path, ['per_page' => self::PAGE_SIZE, 'page' => $page]);
            $latest = $this->latestMarkIn($this->eventsOf($read->body)) ?? $latest;

            // Only the `Link` header ends the scan, because a page can come back short and still name a next one.
            if (!$read->hasNextPage) {
                return null !== $latest && $this->isIntakts($latest);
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

        return array_map(static fn (mixed $event): array => is_array($event) ? $event : throw new ForgeReadFailed('GitHub listed an event that is not an object.'), $events);
    }

    /**
     * @param list<array<mixed>> $events
     *
     * @return array<mixed>|null
     */
    private function latestMarkIn(array $events): ?array
    {
        $marks = array_values(array_filter($events, fn (array $event): bool => self::LABELED === ($event['event'] ?? null) && $this->namesTheMark($event)));

        return [] === $marks ? null : $marks[count($marks) - 1];
    }

    /**
     * @param array<mixed> $event
     */
    private function namesTheMark(array $event): bool
    {
        $label = $event['label'] ?? null;

        return is_array($label) && GitHubOpenBlockers::LABEL === ($label['name'] ?? null);
    }

    /**
     * @param array<mixed> $event
     */
    private function isIntakts(array $event): bool
    {
        $app = $event['performed_via_github_app'] ?? null;
        $id = is_array($app) ? ($app['id'] ?? null) : null;

        return is_int($id) && (string) $id === trim($this->appId);
    }
}
