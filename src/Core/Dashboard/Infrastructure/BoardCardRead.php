<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Dashboard\Domain\Board;
use Intakt\Core\Dashboard\Domain\BuildTask;
use Intakt\Core\Dashboard\Domain\Review;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// One ledger snapshot's board, placed first and priced after, so the cards a page or a push shows are priced and marked from the same snapshot that placed every card; excluded from the container because LedgerReviewPages builds one per read.
#[Exclude]
final readonly class BoardCardRead
{
    private Board $placed;

    /**
     * @param list<Review>    $cards
     * @param list<BuildTask> $tasks
     */
    public function __construct(
        private LedgerRounds $rounds,
        private DateTimeImmutable $now,
        private array $cards,
        private array $tasks,
    ) {
        $this->placed = new Board($now, $cards, $tasks);
    }

    // Every card placed and counted, none priced or marked, so the redirects, the counts, Working now and the page selection read it before any card is priced.
    public function board(): Board
    {
        return $this->placed;
    }

    // The placed board with only the shown cards priced and marked, every other card kept as placed; matched by identity, because the cards come from board() of this read.
    /**
     * @param list<Review> $shown
     */
    public function shownWith(array $shown): Board
    {
        $once = [];

        foreach ($shown as $card) {
            $once[spl_object_id($card)] = $card;
        }

        $priced = array_combine(array_keys($once), $this->rounds->priced(array_values($once)));

        return new Board($this->now, array_map(static fn (Review $card): Review => $priced[spl_object_id($card)] ?? $card, $this->cards), $this->tasks);
    }

    // Every card priced and marked, because a reader of cardBoardOf() shows every card rather than a page.
    public function everyCardShown(): Board
    {
        return $this->shownWith($this->cards);
    }
}
