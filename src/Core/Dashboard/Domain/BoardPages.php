<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

// How many cards each column shows: the first page of every column, or more pages of the one column the reader asked Show more of; the board's order and its choice of cards live here together, because the card read completes only the cards this choice keeps.
final readonly class BoardPages
{
    public function __construct(
        private int $limit = Board::PAGE_LIMIT,
        private ?BoardColumn $column = null,
        private int $pages = 1,
    ) {
    }

    public function shownIn(BoardColumn $column): int
    {
        return $column === $this->column ? $this->limit * $this->pages : $this->limit;
    }

    public function nextPageOf(BoardColumn $column): int
    {
        return ($column === $this->column ? $this->pages : 1) + 1;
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

    // The keys of the reviews the board shows: each column's shown cards in the board's order, and every review still in progress, because Working now lists those wherever their column's page ends.
    /**
     * @param list<Review> $reviews
     *
     * @return list<int>
     */
    public function shownOf(array $reviews): array
    {
        $taken = [];
        $shown = [];

        foreach ($this->newestFirst($reviews) as $key => $review) {
            $column = $review->column();
            $taken[$column->value] = ($taken[$column->value] ?? 0) + 1;

            if ($taken[$column->value] <= $this->shownIn($column) || $review->activeRound() instanceof ReviewedRound) {
                $shown[] = $key;
            }
        }

        return $shown;
    }
}
