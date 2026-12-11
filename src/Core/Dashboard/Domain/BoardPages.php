<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

// How many cards each column shows: the first page of every column over every project and over each project, or more pages of the one column (and project, if named) the reader asked Show more of; the board's order and its choice of cards live here together, because the card read completes only the cards this choice keeps.
final readonly class BoardPages
{
    // Ten pages, so one answer shows at most 120 cards of the paged column whatever page its address asks for, because each shown card costs a replay-mark query per round.
    public const int WINDOW = 10;

    public function __construct(
        private int $limit = Board::PAGE_LIMIT,
        private ?BoardColumn $column = null,
        private int $pages = 1,
        private ?string $project = null,
    ) {
    }

    // A view is a column's cards of every project (null) or of one project, because the project filter runs in the browser and must find the first page of whichever project it shows.
    public function skippedIn(BoardColumn $column, ?string $project, int $count): int
    {
        return $this->limit * max(0, $this->pageOf($column, $project, $count) - self::WINDOW);
    }

    public function shownUntil(BoardColumn $column, ?string $project, int $count): int
    {
        return $this->limit * $this->pageOf($column, $project, $count);
    }

    public function nextPageOf(BoardColumn $column, ?string $project, int $count): int
    {
        return $this->pageOf($column, $project, $count) + 1;
    }

    // Latest round's start first, ties in the order read, because a stable sort keeps the ledger order of rounds started together.
    /**
     * @template T of array-key
     *
     * @param array<T, Review> $reviews
     *
     * @return array<T, Review>
     */
    public function newestFirst(array $reviews): array
    {
        uasort($reviews, static fn (Review $one, Review $other): int => $other->latest()->startedAt <=> $one->latest()->startedAt);

        return $reviews;
    }

    // Keys kept, because shownOf() names the reviews to price by their keys; $every must hold one column's cards in the board's order.
    /**
     * @template T of array-key
     *
     * @param array<T, Review> $every
     *
     * @return array<T, Review>
     */
    public function pageIn(BoardColumn $column, ?string $project, array $every): array
    {
        $cards = null === $project ? $every : array_filter($every, static fn (Review $review): bool => $review->project === $project);
        $skipped = $this->skippedIn($column, $project, count($cards));

        return array_slice($cards, $skipped, $this->shownUntil($column, $project, count($cards)) - $skipped, true);
    }

    // The keys of the reviews some view shows, so at most one window per project per column is priced and marked; a review in progress off every page is left out, because Working now shows neither its cost nor its mark.
    /**
     * @param list<Review> $reviews
     *
     * @return list<int>
     */
    public function shownOf(array $reviews): array
    {
        $ordered = $this->newestFirst($reviews);
        $shown = [];

        foreach (BoardColumn::cases() as $column) {
            $every = array_filter($ordered, static fn (Review $review): bool => $review->column() === $column);

            foreach ([null, ...array_unique(array_map(static fn (Review $review): string => $review->project, $every))] as $project) {
                $shown += $this->pageIn($column, $project, $every);
            }
        }

        return array_keys($shown);
    }

    // A page past the view's last shows its last, so an old link to a column that has since shrunk still shows cards.
    private function pageOf(BoardColumn $column, ?string $project, int $count): int
    {
        if ($column !== $this->column || $project !== $this->project) {
            return 1;
        }

        return max(1, min($this->pages, (int) ceil($count / $this->limit)));
    }
}
