<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

// The counts come from every card of the column, so the selected cards never lower a column's or a project's number. A scope is a project, or '' for every project.
final readonly class BoardColumnPage
{
    // The card scopes are keyed by object id, because they belong to the very Review objects of this one board read, which the template asks about.
    /**
     * @param list<Review>                       $cards
     * @param array<array-key, int>              $projectCounts
     * @param array<int, non-empty-list<string>> $cardScopes
     */
    public function __construct(
        public array $cards,
        public int $count,
        private array $projectCounts,
        private array $cardScopes,
        private string $pagedScope,
        private int $pagedPage,
    ) {
    }

    public function countOf(string $project): int
    {
        return $this->projectCounts[$project] ?? 0;
    }

    // Empty for a card the page keeps only as its project's first page while that project shows a later one.
    /**
     * @return list<string>
     */
    public function scopesOf(Review $card): array
    {
        return $this->cardScopes[spl_object_id($card)] ?? [];
    }

    /**
     * @return list<string>
     */
    public function scopes(): array
    {
        return ['', ...array_map(strval(...), array_keys($this->projectCounts))];
    }

    public function pageIn(string $scope): int
    {
        return $scope === $this->pagedScope ? $this->pagedPage : 1;
    }

    // At most one page, because Show more opens the next page and not every older card.
    public function nextCountIn(string $scope): int
    {
        $total = '' === $scope ? $this->count : $this->countOf($scope);

        return max(0, min(Board::PAGE_LIMIT, $total - $this->pageIn($scope) * Board::PAGE_LIMIT));
    }
}
