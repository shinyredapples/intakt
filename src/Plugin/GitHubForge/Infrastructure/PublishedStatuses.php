<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Intakt\Plugin\Forge\Contract\StatusPublication;
use JsonException;
use stdClass;

// Read back before a retry-safe verdict's status is posted, because Messenger redelivers a publication whose status GitHub already stored, and the comment's marker alone lets the status through again.
final readonly class PublishedStatuses
{
    private const string CONTEXT = 'intakt/review';
    private const int PAGE_SIZE = 100;
    private const int MAX_PAGES = 30;

    public function __construct(
        private PartIssueCalls $calls,
    ) {
    }

    // None or one, so the caller posts what is there without a branch of its own.
    /**
     * @return list<array{state: string, context: string, description: string}>
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function notYetPublished(PullRequestAddress $address, PublishedVerdict $verdict): array
    {
        $status = ['state' => $verdict->status->value, 'context' => self::CONTEXT, 'description' => $verdict->description];

        if (StatusPublication::Never === $verdict->statusPublication) {
            return [];
        }

        return StatusPublication::UnlessPublished === $verdict->statusPublication && $this->standsOnTheHead($address, $verdict, $status) ? [] : [$status];
    }

    // Every page until the `Link` header names no next one, also after a match, because a match on a later page must still stop the write and an unreadable later page must fail the read before the comment is posted.
    /**
     * @param array{state: string, context: string, description: string} $status
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    private function standsOnTheHead(PullRequestAddress $address, PublishedVerdict $verdict, array $status): bool
    {
        $path = $address->repositoryPath().'/commits/'.$verdict->head->hash.'/status';
        $found = false;
        for ($page = 1; $page <= self::MAX_PAGES; ++$page) {
            $read = $this->calls->readInPlace($path, ['per_page' => self::PAGE_SIZE, 'page' => $page]);
            $found = array_any($this->statusesIn($read->body), static fn (stdClass $row): bool => $status === ['state' => $row->state ?? null, 'context' => $row->context ?? null, 'description' => $row->description ?? null]) || $found;

            if (!$read->hasNextPage) {
                return $found;
            }
        }

        throw new ForgeReadFailed('The head holds more statuses than this forge reads before a post.');
    }

    // Decoded keeping objects, because an associative decode reads `{}` and `[]` alike, so an object in place of the list, or a row that is no object, fails the read instead of passing as no status.
    /**
     * @return list<stdClass>
     *
     * @throws ForgeReadFailed
     */
    private function statusesIn(string $body): array
    {
        try {
            $answer = json_decode($body, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $invalid) {
            throw new ForgeReadFailed('GitHub listed the statuses of a head as something other than JSON.', $invalid->getCode(), previous: $invalid);
        }

        $statuses = $answer instanceof stdClass ? ($answer->statuses ?? null) : null;
        if (!is_array($statuses) || !array_is_list($statuses)) {
            throw $this->unreadable();
        }

        return array_map(fn (mixed $row): stdClass => $row instanceof stdClass ? $row : throw $this->unreadable(), $statuses);
    }

    private function unreadable(): ForgeReadFailed
    {
        return new ForgeReadFailed('GitHub answered the statuses of a head without a list of status objects.');
    }
}
