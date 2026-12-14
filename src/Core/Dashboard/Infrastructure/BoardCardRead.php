<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Dashboard\Domain\Board;
use Intakt\Core\Dashboard\Domain\BuildTask;
use Intakt\Core\Dashboard\Domain\Review;
use Intakt\Core\Dashboard\Domain\ReviewedRound;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// One board, placed first from the rows that place cards and completed after, so only the cards a page or a push shows, and the reviews Working now lists, read their reviewers and calls; excluded from the container because LedgerReviewPages builds one per read.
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
        private Ledger $ledger,
        private DateTimeImmutable $now,
        private array $cards,
        private array $tasks,
    ) {
        $this->placed = new Board($now, $cards, $tasks);
    }

    // Every card placed and counted, none with its reviewers, cost or mark, so the redirects, the counts and the page selection read it before any card's history is read.
    public function board(): Board
    {
        return $this->placed;
    }

    // The placed board with the shown cards priced and marked and every review in progress given its reviewers for Working now, every other card kept as placed; matched by identity, because the cards come from board() of this read (#4858, #4859).
    /**
     * @param list<Review> $shown
     */
    public function shownWith(array $shown): Board
    {
        $once = $this->byIdentity($shown);
        $working = array_diff_key($this->byIdentity($this->placed->runningReviews()), $once);
        $this->readHistoryOf([...array_values($once), ...array_values($working)]);
        $completed = array_combine(array_keys($once), $this->rounds->priced($this->rounds->withHistory(array_values($once))))
            + array_combine(array_keys($working), $this->rounds->withHistory(array_values($working)));

        return new Board($this->now, array_map(static fn (Review $card): Review => $completed[spl_object_id($card)] ?? $card, $this->cards), $this->tasks);
    }

    /**
     * @param list<Review> $cards
     *
     * @return array<int, Review>
     */
    private function byIdentity(array $cards): array
    {
        $once = [];

        foreach ($cards as $card) {
            $once[spl_object_id($card)] = $card;
        }

        return $once;
    }

    // From the rows that name the cards' rounds, then those that name their calls, because a settled call's row names only its call, as LedgerReviewPages::reviewOf() reads one review.
    /**
     * @param list<Review> $cards
     */
    private function readHistoryOf(array $cards): void
    {
        $rounds = array_merge([], ...array_map(static fn (Review $card): array => array_map(static fn (ReviewedRound $round): string => $round->round, $card->rounds), $cards));

        // A board with no card shown and nobody working reads nothing more.
        if ([] === $rounds) {
            return;
        }

        $this->rounds->addHistory($this->ledger->readOfKindsMentioning(new Mentions(...$rounds), LedgerEventKind::UsageRecorded, ...RoundPayloads::REVIEWER_ROWS));
        $this->rounds->addHistory($this->ledger->readOfKindsMentioning(new Mentions(...$this->rounds->callsOf($rounds)), LedgerEventKind::UsageRecorded));
    }
}
