<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

// How many cards each column shows: the first page of every column, or more pages of the one column the reader asked Show more of; the board's order and its choice of cards live here together, because the card read completes only the cards this choice keeps.
final readonly class BoardPages
{
    // Ten pages, so one answer shows at most 120 cards of the paged column whatever page its address asks for, because each shown card costs a replay-mark query per round.
    public const int WINDOW = 10;

    public function __construct(
        private int $limit = Board::PAGE_LIMIT,
        private ?BoardColumn $column = null,
        private int $pages = 1,
    ) {
    }

    // The cards before the shown ones, past the window of the asked page.
    public function skippedIn(BoardColumn $column, int $count): int
    {
        return $this->limit * max(0, $this->pageOf($column, $count) - self::WINDOW);
    }

    // The cards up to the last shown one, counted from the column's first.
    public function shownUntil(BoardColumn $column, int $count): int
    {
        return $this->limit * $this->pageOf($column, $count);
    }

    public function nextPageOf(BoardColumn $column, int $count): int
    {
        return $this->pageOf($column, $count) + 1;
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
        $ordered = $this->newestFirst($reviews);
        $counts = array_count_values(array_map(static fn (Review $review): string => $review->column()->value, $ordered));
        $taken = [];
        $shown = [];

        foreach ($ordered as $key => $review) {
            $column = $review->column();
            $count = $counts[$column->value];
            $taken[$column->value] = ($taken[$column->value] ?? 0) + 1;
            $onPage = $taken[$column->value] > $this->skippedIn($column, $count) && $taken[$column->value] <= $this->shownUntil($column, $count);

            if ($onPage || $review->activeRound() instanceof ReviewedRound) {
                $shown[] = $key;
            }
        }

        return $shown;
    }

    // A page past the column's last shows its last, so an old link to a column that has since shrunk still shows cards.
    private function pageOf(BoardColumn $column, int $count): int
    {
        if ($column !== $this->column) {
            return 1;
        }

        return max(1, min($this->pages, (int) ceil($count / $this->limit)));
    }
}
