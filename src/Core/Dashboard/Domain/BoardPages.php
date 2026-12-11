<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

// The cards a board request shows: per column the first page over every project and the first page of each project, so the browser's project filter finds its project's newest cards without a request; the requested column's page for the requested scope starts at the requested offset instead. The counts stay the Board's, over every card.
final readonly class BoardPages
{
    // The scope '' is every project, the value of the project filter's All projects, because no project name is empty.
    public function __construct(
        private Board $board,
        public string $scope,
        private ?BoardColumn $paged,
        private int $offset,
    ) {
    }

    /**
     * @return list<BoardPage>
     */
    public function pagesOf(BoardColumn $column): array
    {
        $cards = $this->board->cardsIn($column);
        $projects = array_values(array_unique(array_map(static fn (Review $card): string => $card->project, $cards)));

        return [
            $this->pageOf($column, '', $cards),
            ...array_map(fn (string $project): BoardPage => $this->pageOf($column, $project, $this->cardsOfProject($cards, $project)), $projects),
        ];
    }

    // Each card once, because the page over every project and a project's page often share a card, and a column must not show it twice.
    /**
     * @return list<PagedCard>
     */
    public function cardsIn(BoardColumn $column): array
    {
        $scopes = [];
        foreach ($this->pagesOf($column) as $page) {
            foreach ($page->cards as $card) {
                $scopes[spl_object_id($card)][] = $page->scope;
            }
        }

        $paged = [];
        foreach ($this->board->cardsIn($column) as $card) {
            if (isset($scopes[spl_object_id($card)])) {
                $paged[] = new PagedCard($card, $scopes[spl_object_id($card)]);
            }
        }

        return $paged;
    }

    /**
     * @param list<Review> $cards
     */
    private function pageOf(BoardColumn $column, string $scope, array $cards): BoardPage
    {
        $offset = $column === $this->paged && $scope === $this->scope ? $this->offset : 0;

        return new BoardPage($scope, $offset, $cards);
    }

    /**
     * @param list<Review> $cards
     *
     * @return list<Review>
     */
    private function cardsOfProject(array $cards, string $project): array
    {
        return array_values(array_filter($cards, static fn (Review $card): bool => $card->project === $project));
    }
}
