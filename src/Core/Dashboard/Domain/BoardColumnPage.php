<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

// The counts come from every card of the column, so the selected cards never lower a column's or a project's number.
final readonly class BoardColumnPage
{
    /**
     * @param list<Review>           $cards
     * @param array<array-key, int> $projectCounts
     */
    public function __construct(
        public array $cards,
        public int $count,
        private array $projectCounts,
    ) {
    }

    public function countOf(string $project): int
    {
        return $this->projectCounts[$project] ?? 0;
    }
}
