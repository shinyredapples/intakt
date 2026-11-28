<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use JsonException;

// From the issue's events, because the issue itself only says that it was reopened at some time, never when.
final readonly class IssueReopenings
{
    private const int PAGE_SIZE = 100;
    private const int MAX_PAGES = 30;
    private const string REOPENED = 'reopened';

    public function __construct(
        private PartIssueCalls $calls,
        private GitHubMoments $moments,
    ) {
    }

    // Strictly later, because GitHub counts whole seconds, and a reopening in the second of the moment may have come before it.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function hasOneAfter(string $repositoryPath, int $number, string $moment): bool
    {
        $after = $this->moments->parse($moment);
        for ($page = 1; $page <= self::MAX_PAGES; ++$page) {
            $events = $this->page($repositoryPath.'/issues/'.$number.'/events', $page);
            if (array_any($events, fn (array $event): bool => self::REOPENED === $event['event'] && $this->moments->parse($event['created_at']) > $after)) {
                return true;
            }

            if (count($events) < self::PAGE_SIZE) {
                return false;
            }
        }

        throw new ForgeReadFailed('The issue holds more events than this forge reads.');
    }

    /**
     * @return list<array{event: string, created_at: string}>
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    private function page(string $path, int $page): array
    {
        $answer = $this->calls->readInPlace($path, ['per_page' => self::PAGE_SIZE, 'page' => $page])->body;

        try {
            $events = json_decode($answer, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $invalid) {
            throw new ForgeReadFailed('GitHub listed the events of an issue as something other than JSON.', $invalid->getCode(), previous: $invalid);
        }

        // `{}` decodes to the same empty array as `[]`, so only the answer's first character tells an empty object from an empty list.
        if (!is_array($events) || !array_is_list($events) || !str_starts_with(ltrim($answer), '[')) {
            throw new ForgeReadFailed('GitHub answered an event listing that is not a list.');
        }

        return array_map($this->event(...), $events);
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
}
