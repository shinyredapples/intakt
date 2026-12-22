<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use DateTimeImmutable;

final readonly class Moments
{
    /**
     * @param list<DateTimeImmutable> $all
     */
    public function __construct(public array $all)
    {
    }

    /**
     * @param list<PullRequest> $pullRequests
     */
    public static function ofMerges(array $pullRequests): self
    {
        return new self(array_values(array_filter(array_map(static fn (PullRequest $pullRequest): ?DateTimeImmutable => $pullRequest->merged, $pullRequests))));
    }

    public function before(DateTimeImmutable $end): self
    {
        return new self(array_values(array_filter($this->all, static fn (DateTimeImmutable $moment): bool => $moment < $end)));
    }

    /**
     * @return array<string, int>
     */
    public function perDay(): array
    {
        $perDay = array_count_values(array_map(static fn (DateTimeImmutable $moment): string => $moment->format('Y-m-d'), $this->all));
        ksort($perDay);

        return $perDay;
    }

    public function inWeekFrom(DateTimeImmutable $monday): int
    {
        $next = $monday->modify('+7 days');

        return count(array_filter($this->all, static fn (DateTimeImmutable $moment): bool => $moment >= $monday && $moment < $next));
    }
}
