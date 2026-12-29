<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use DateTimeImmutable;

final readonly class Issue
{
    public function __construct(
        public ?int $milestone,
        public DateTimeImmutable $created,
        public ?DateTimeImmutable $closed,
        public bool $dropped,
    ) {
    }

    /**
     * @param list<self> $issues
     *
     * @return list<self>
     */
    public static function before(array $issues, DateTimeImmutable $end): array
    {
        $created = array_values(array_filter($issues, static fn (self $issue): bool => $issue->created < $end));

        return array_map(static fn (self $issue): self => $issue->isOpen() || $issue->closed < $end ? $issue : new self($issue->milestone, $issue->created, null, false), $created);
    }

    public function isOpen(): bool
    {
        return !$this->closed instanceof DateTimeImmutable;
    }

    public function isDone(): bool
    {
        return $this->closed instanceof DateTimeImmutable && !$this->dropped;
    }
}
