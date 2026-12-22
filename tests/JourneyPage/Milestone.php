<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use DateTimeImmutable;

final readonly class Milestone
{
    public function __construct(
        public int $number,
        public string $title,
        public string $goal,
        public ?DateTimeImmutable $due,
    ) {
    }

    /**
     * @param list<self> $milestones
     *
     * @return list<self>
     */
    public static function byDueDate(array $milestones): array
    {
        usort($milestones, static fn (self $a, self $b): int => [$a->due?->getTimestamp() ?? PHP_INT_MAX, $a->number] <=> [$b->due?->getTimestamp() ?? PHP_INT_MAX, $b->number]);

        return $milestones;
    }

    /**
     * @param array<int, Issue> $issues
     *
     * @return array<int, Issue>
     */
    public function own(array $issues): array
    {
        return array_filter($issues, fn (Issue $issue): bool => $issue->milestone === $this->number);
    }
}
