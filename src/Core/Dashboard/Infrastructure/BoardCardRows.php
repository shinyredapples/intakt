<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Dashboard\Domain\Review;
use Intakt\Core\Dashboard\Domain\ReviewedRound;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Feeds a board's LedgerRounds in two steps, the rows that place every card first and the history of the cards a page shows after, because the reviewer and usage rows are most of a busy ledger (#4859); excluded from the container because LedgerReviewPages builds one per read.
#[Exclude]
final class BoardCardRows
{
    // The rows that place and count every card: its rounds, the judge's calls and the pull request's close and reopen, read together because a close is compared with a start by place.
    public const array PLACING = [LedgerEventKind::ReviewStarted, LedgerEventKind::JudgeDone, LedgerEventKind::HeadForgotten, LedgerEventKind::HeadReopened];

    // By id, because the reads of a card's rounds and of its calls both find a call's start, and a board may show the same card twice.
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

    // From the rows that name the cards' rounds, then those that name their calls, because a settled call's row names only its call, as LedgerReviewPages::reviewOf() reads one review.
    /**
     * @param list<Review> $cards
     */
    public function readHistoryOf(array $cards): void
    {
        $rounds = array_merge([], ...array_map(static fn (Review $card): array => array_map(static fn (ReviewedRound $round): string => $round->round, $card->rounds), $cards));

        // A board with no card shown and nobody working has no history to read, so it sends no query.
        if ([] === $rounds) {
            return;
        }

        $this->addHistory($this->ledger->readOfKindsMentioning(new Mentions(...$rounds), LedgerEventKind::UsageRecorded, ...RoundPayloads::REVIEWER_ROWS));
        $this->addHistory($this->ledger->readOfKindsMentioning(new Mentions(...$this->rounds->callsOf($rounds)), LedgerEventKind::UsageRecorded));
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
