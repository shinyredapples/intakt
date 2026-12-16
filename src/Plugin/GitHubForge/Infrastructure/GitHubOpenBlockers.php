<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use JsonException;
use stdClass;

// GitHub's issue listing filtered by the label, read a page at a time, because a project has a handful of blockers at a time and the caller stops at the first page that already answers.
final readonly class GitHubOpenBlockers
{
    public const string LABEL = 'blocker';
    public const int MAX_PAGES = 10;
    private const int PAGE_SIZE = 100;

    public function __construct(
        private PartIssueCalls $calls,
    ) {
    }

    // Checked on the answer too, because the filter is GitHub's to apply and its answer is not trusted to have applied it.
    // Only the `Link` header says whether a next page follows, because a page can come back short and still name one.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function pageIn(RepositoryAddress $repository, int $page): OpenBlockerPage
    {
        $read = $this->calls->read($repository->path().'/issues', ['state' => 'open', 'labels' => self::LABEL, 'per_page' => self::PAGE_SIZE, 'page' => $page]);

        return new OpenBlockerPage(array_values(array_map($this->numberOf(...), array_filter($this->entriesOf($read->body), $this->isOpenMarkedPullRequest(...)))), $read->hasNextPage);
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
}
