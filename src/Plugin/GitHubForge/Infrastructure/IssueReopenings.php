<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use JsonException;

// From the issue's events, because the issue itself only says that it was reopened at some time, never when.
final readonly class IssueReopenings
{
    private const int PAGE_SIZE = 100;
    private const int MAX_PAGES = 30;
    private const string REOPENED = 'reopened';
    private const string CLOSED = 'closed';

    public function __construct(
        private PartIssueCalls $calls,
        private GitHubMoments $moments,
    ) {
    }

    // By the place in GitHub's list (oldest first) and not by time, because GitHub counts whole seconds, so a close and a reopening in the second of the moment tell their order only by where they are listed. Only a reopening listed after a close from the moment's second on counts, because a close GitHub refused leaves no close there, and the next tick must finish it.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function hasOneAfter(string $repositoryPath, int $number, string $moment): bool
    {
        $after = $this->moments->parse($moment);
        $closed = false;
        for ($page = 1; $page <= self::MAX_PAGES; ++$page) {
            [$events, $hasNextPage] = $this->page($repositoryPath.'/issues/'.$number.'/events', $page);
            if ($this->reopensIn($events, $after, $closed)) {
                return true;
            }

            // Only the `Link` header ends the scan, because a page can come back short and still name a next one.
            if (!$hasNextPage) {
                return false;
            }
        }

        throw new ForgeReadFailed('The issue holds more events than this forge reads.');
    }

    /**
     * @return array{list<array{event: string, created_at: string}>, bool}
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    private function page(string $path, int $page): array
    {
        $read = $this->calls->readInPlace($path, ['per_page' => self::PAGE_SIZE, 'page' => $page]);
        $answer = $read->body;

        try {
            $events = json_decode($answer, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $invalid) {
            throw new ForgeReadFailed('GitHub listed the events of an issue as something other than JSON.', $invalid->getCode(), previous: $invalid);
        }

        // `{}` decodes to the same empty array as `[]`, so only the answer's first character tells an empty object from an empty list.
        if (!is_array($events) || !array_is_list($events) || !str_starts_with(ltrim($answer), '[')) {
            throw new ForgeReadFailed('GitHub answered an event listing that is not a list.');
        }

        return [array_map($this->event(...), $events), $read->hasNextPage];
    }

    /**
     * @return array{event: string, created_at: string}
     *
     * @throws ForgeReadFailed
     */
    private function event(mixed $event): array
    {
        $kind = is_array($event) ? ($event['event'] ?? null) : null;
        $created = is_array($event) ? ($event['created_at'] ?? null) : null;

        return is_string($kind) && is_string($created) ? ['event' => $kind, 'created_at' => $created] : throw new ForgeReadFailed('GitHub listed an event without its kind or time.');
    }

    // Carries whether a close was seen across pages, because the close and the reopening after it can be listed on different pages.
    /**
     * @param list<array{event: string, created_at: string}> $events
     *
     * @throws ForgeReadFailed
     */
    private function reopensIn(array $events, DateTimeImmutable $after, bool &$closed): bool
    {
        foreach ($events as $event) {
            if ($closed && self::REOPENED === $event['event']) {
                return true;
            }

            $closed = $closed || $this->isCloseFrom($event, $after);
        }

        return false;
    }

    /**
     * @param array{event: string, created_at: string} $event
     *
     * @throws ForgeReadFailed
     */
    private function isCloseFrom(array $event, DateTimeImmutable $after): bool
    {
        return self::CLOSED === $event['event'] && $this->moments->parse($event['created_at']) >= $after;
    }
}
