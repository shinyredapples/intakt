<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use JsonException;

// Apart from the failed-job count, because reading one complete listing of a head is a check of its own: one page only, objects only, every entry an object.
final readonly class GitHubRunListing
{
    public function __construct(
        private PartIssueCalls $calls,
    ) {
    }

    /**
     * @param array<string, int|string> $query
     *
     * @return list<array<mixed>>
     */
    public function of(string $path, array $query, string $key): array
    {
        $read = $this->calls->read($path, $query);
        $answer = $this->decoded($read->body);
        $entries = $answer[$key] ?? null;
        if (!is_array($entries) || !array_is_list($entries) || !$this->listsAreArrays($read->body, $key)) {
            throw new ForgeReadFailed(sprintf('GitHub answered without a list of "%s".', $key));
        }

        // A count from the first page alone would leave failed jobs out, so a listing GitHub pages is no read.
        if ($read->hasNextPage || (is_int($answer['total_count'] ?? null) && $answer['total_count'] > count($entries))) {
            throw new ForgeReadFailed(sprintf('GitHub listed more "%s" than one page for one head.', $key));
        }

        return array_map(static fn (mixed $entry): array => is_array($entry) ? $entry : throw new ForgeReadFailed(sprintf('GitHub listed a "%s" entry that is not an object.', $key)), $entries);
    }

    /**
     * @return array<mixed>
     */
    private function decoded(string $body): array
    {
        try {
            $answer = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $invalid) {
            throw new ForgeReadFailed('GitHub answered a CI read with something other than JSON.', $invalid->getCode(), previous: $invalid);
        }

        // `[]` decodes to the same empty array as `{}`, so only the answer's first character tells a listing object from a list.
        return is_array($answer) && str_starts_with(ltrim($body), '{') ? $answer : throw new ForgeReadFailed('GitHub answered a CI read with something other than an object.');
    }

    // Associative decoding turns `{"0":{}}` and `{}` into lists, so the object form is told apart on a second decode.
    private function listsAreArrays(string $body, string $key): bool
    {
        $shape = json_decode($body, false);
        $entries = is_object($shape) ? (get_object_vars($shape)[$key] ?? null) : null;

        return is_array($entries) && array_all($entries, static fn (mixed $entry): bool => !is_object($entry) || !array_key_exists('pull_requests', get_object_vars($entry)) || is_array(get_object_vars($entry)['pull_requests']));
    }
}
