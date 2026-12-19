<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Closure;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Intakt\Plugin\Forge\Contract\VerdictPublication;
use JsonException;
use stdClass;

// Read from the commit's combined status, which holds the newest status of each context, because a hand-over caught up on every pass must find the status an earlier pass wrote and write none again.
final readonly class ShownReviewStatus
{
    private const int PAGE_SIZE = 100;

    // Bounded, because the combined status lists one entry per context and a listing without end must fail the delivery instead of reading forever.
    private const int MAX_PAGES = 10;

    public function __construct(
        private PartIssueCalls $calls,
    ) {
    }

    // A verdict's status is always written, because a redelivered verdict posting it again changes nothing a reader sees; only a hand-over reads first.
    /**
     * @param Closure(): void $write
     *
     * @throws ForgeWriteFailed
     */
    public function writeUnlessShown(PullRequestAddress $address, PublishedVerdict $verdict, Closure $write): void
    {
        if (VerdictPublication::Verdict === $verdict->publication || !$this->shows($address, $verdict)) {
            $write();
        }
    }

    // A failed or malformed read fails the publication, because a status that could not be read is no proof that it is missing, and the retry reads again.
    /**
     * @throws ForgeWriteFailed
     */
    // Every page until the `Link` header names no next one, because a head with many checks lists Intakt's context on any page; a listing longer than the pages read is no proof the status is missing.
    private function shows(PullRequestAddress $address, PublishedVerdict $verdict): bool
    {
        for ($page = 1; $page <= self::MAX_PAGES; ++$page) {
            [$statuses, $hasNextPage] = $this->statusesAt($address, $verdict, $page);
            if (array_any($statuses, static fn (stdClass $status): bool => GitHubForge::STATUS_CONTEXT === ($status->context ?? null)
                && $verdict->status->value === ($status->state ?? null)
                && $verdict->description === ($status->description ?? null))) {
                return true;
            }

            if (!$hasNextPage) {
                return false;
            }
        }

        throw new ForgeWriteFailed(sprintf('GitHub listed the head\'s statuses on more than %d pages.', self::MAX_PAGES));
    }

    // Decoded keeping objects, because an associative decode turns `{}` and `[]` into the same empty array and would take an object in place of the list for a list without Intakt's status.
    /**
     * @return array{list<stdClass>, bool}
     *
     * @throws ForgeWriteFailed
     */
    private function statusesAt(PullRequestAddress $address, PublishedVerdict $verdict, int $page): array
    {
        try {
            $read = $this->calls->readInPlace($address->repositoryPath().'/commits/'.$verdict->head->hash.'/status', ['per_page' => self::PAGE_SIZE, 'page' => $page]);
            $combined = json_decode($read->body, false, flags: JSON_THROW_ON_ERROR);

            return [$this->listedIn($combined), $read->hasNextPage];
        } catch (ForgeReadFailed|JsonException $failure) {
            throw new ForgeWriteFailed('The head\'s statuses could not be read before the hand-over: '.$failure->getMessage(), 0, $failure);
        }
    }

    // Every row an object, because a row that cannot be read might be Intakt's status, so a listing with one is no proof the status is missing.
    /**
     * @return list<stdClass>
     *
     * @throws ForgeReadFailed
     */
    private function listedIn(mixed $combined): array
    {
        $statuses = $combined instanceof stdClass ? ($combined->statuses ?? null) : null;
        if (!is_array($statuses) || !array_is_list($statuses)) {
            throw new ForgeReadFailed('GitHub answered the read of the head\'s statuses without a list of statuses.');
        }

        return array_map(static fn (mixed $status): stdClass => $status instanceof stdClass ? $status : throw new ForgeReadFailed('GitHub listed a status of the head that is not an object.'), $statuses);
    }
}
