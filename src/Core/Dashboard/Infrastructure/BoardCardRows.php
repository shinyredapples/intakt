<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Dashboard\Domain\Review;
use Intakt\Core\Dashboard\Domain\ReviewedRound;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Feeds a board's LedgerRounds in two steps, the rows that place every card first and the history of the cards a page shows after, because the reviewer and usage rows are most of a busy ledger (#4859); excluded from the container because LedgerReviewPages builds one per read.
#[Exclude]
final class BoardCardRows
{
    // The rows that place and count every card: its rounds, the judge's calls and the pull request's close and reopen, read together because a close is compared with a start by place.
    public const array PLACING = [LedgerEventKind::ReviewStarted, LedgerEventKind::JudgeDone, LedgerEventKind::HeadForgotten, LedgerEventKind::HeadReopened];

    // By id, because a read that completes its board again, for another page, reads rows its earlier completion already added.
    /** @var array<string, true> */
    private array $historyAdded = [];

    public function __construct(private readonly LedgerRounds $rounds, private readonly Ledger $ledger)
    {
    }

    // Only the rows of PLACING, so a card read given the whole ledger places its cards from the same rows as one read by kind.
    public function place(RecordedEvents $events): void
    {
        foreach ($events as $recorded) {
            if (in_array($recorded->event->kind, self::PLACING, true)) {
                $this->rounds->add($recorded);
            }
        }
    }

    // In one read by kind from the oldest start among the cards' rounds on, because every reviewer and usage row of a round, a settled call's row naming only its call too, is appended after that start; a search of the payload text for the rounds and calls compared every older row of the ledger as well. The rows of other rounds read with them are kept by round and call, so they change no card and no shown card's cost.
    /**
     * @param list<Review> $cards
     */
    public function readHistoryOf(array $cards): void
    {
        $rounds = array_merge([], ...array_map(static fn (Review $card): array => array_map(static fn (ReviewedRound $round): string => $round->round, $card->rounds), $cards));
        $first = $this->rounds->firstStartRowOf($rounds);

        // A board with no card shown and nobody working has no history to read, so it sends no query.
        if (null === $first) {
            return;
        }

        $this->addHistory($this->ledger->readOfKindsFrom($first, LedgerEventKind::UsageRecorded, ...RoundPayloads::REVIEWER_ROWS));
    }

    // Only reviewer and usage rows, each once, because they are read after the cards were placed, and a judge's call or a close read then would move a card the counts already placed.
    private function addHistory(RecordedEvents $events): void
    {
        foreach ($events as $recorded) {
            $id = $recorded->id->toRfc4122();

            if (!isset($this->historyAdded[$id]) && in_array($recorded->event->kind, [...RoundPayloads::REVIEWER_ROWS, LedgerEventKind::UsageRecorded], true)) {
                $this->historyAdded[$id] = true;
                $this->rounds->add($recorded);
            }
        }
    }
}
