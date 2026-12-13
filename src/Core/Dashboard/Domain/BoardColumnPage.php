<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

// The counts come from every card of the column, so the selected cards never lower a column's or a project's number. A scope is a project, or '' for every project, or a later page of one (pageScope()).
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
        private string $pagedProject,
        private int $pagedPage,
    ) {
    }

    public function countOf(string $project): int
    {
        return $this->projectCounts[$project] ?? 0;
    }

    // A project name is a folder name, so it never holds a slash, and a later page's scope never names a project.
    public static function pageScope(string $scope, int $page): string
    {
        return $scope.'/'.$page;
    }

    /**
     * @return list<string>
     */
    public function scopesOf(Review $card): array
    {
        return $this->cardScopes[spl_object_id($card)] ?? [];
    }

    // Strict, because Twig's `in` compares loosely and PHP 8 counts '1' and '01' as equal, so a card of project 1 would show on the page of project 01.
    public function holdsIn(Review $card, string $scope): bool
    {
        return in_array($scope, $this->scopesOf($card), true);
    }

    // The later page's scope comes last, beside the first pages, because the reader can choose another project and come back to the first page of its own (#4875).
    /**
     * @return list<string>
     */
    public function scopes(): array
    {
        return ['', ...array_map(strval(...), array_keys($this->projectCounts)), ...($this->isPaged() ? [$this->shownScope()] : [])];
    }

    public function isPaged(): bool
    {
        return $this->pagedPage > 1;
    }

    // The project the request names, or '' for every project, so the browser knows whose choice the later page belongs to.
    public function pagedProject(): string
    {
        return $this->pagedProject;
    }

    // The paged column's cards start off the page unless they hold this scope, because the server shows the request's page before assets/column-more.js runs.
    public function shownScope(): string
    {
        return $this->isPaged() ? self::pageScope($this->pagedProject, $this->pagedPage) : $this->pagedProject;
    }

    public function pageIn(string $scope): int
    {
        return $this->isLaterPage($scope) ? $this->pagedPage : 1;
    }

    // The project whose cards a scope pages, null for every project, so a later page's links name the project the request named.
    public function projectIn(string $scope): ?string
    {
        $project = $this->isLaterPage($scope) ? $this->pagedProject : $scope;

        return '' === $project ? null : $project;
    }

    // At most one page, because Show more opens the next page and not every older card.
    public function nextCountIn(string $scope): int
    {
        $project = $this->projectIn($scope);
        $total = null === $project ? $this->count : $this->countOf($project);

        return max(0, min(Board::PAGE_LIMIT, $total - $this->pageIn($scope) * Board::PAGE_LIMIT));
    }

    private function isLaterPage(string $scope): bool
    {
        return $this->isPaged() && $scope === $this->shownScope();
    }
}
