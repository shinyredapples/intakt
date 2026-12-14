<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Dashboard\Domain\Review;
use Intakt\Core\Dashboard\Domain\ReviewedRound;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Uid\Uuid;

// Feeds a board's LedgerRounds in two steps, the rows that place every card first and the history of the cards a page shows after, because the reviewer and usage rows are most of a busy ledger (#4859); excluded from the container because LedgerReviewPages builds one per read.
#[Exclude]
final class BoardCardRows
{
    // The rows that place and count every card: its rounds, the judge's calls and the pull request's close and reopen, read together because a close is compared with a start by place.
    public const array PLACING = [LedgerEventKind::ReviewStarted, LedgerEventKind::JudgeDone, LedgerEventKind::HeadForgotten, LedgerEventKind::HeadReopened];

    // By id, because a read that completes its board again, for another page, reads rows its earlier completion already added.
    /** @var array<string, true> */
    private array $historyAdded = [];

    // The calls a kept row tied to one of the completed cards' rounds, because the call's settled row, appended later, names only the call.
    /** @var array<string, true> */
    private array $cardCalls = [];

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

    // In one read by kind from the oldest start among the cards' rounds on, because every reviewer and usage row of a round, a settled call's row naming only its call too, is appended after that start; a search of the payload text for the rounds and calls compared every older row of the ledger as well.
    /**
     * @param list<Review> $cards
     */
    public function readHistoryOf(array $cards): void
    {
        $rounds = array_merge([], ...array_map(static fn (Review $card): array => array_map(static fn (ReviewedRound $round): string => $round->round, $card->rounds), $cards));
        $first = $this->rounds->firstStartRowOf($rounds);

        // A board with no card shown and nobody working has no history to read, so it sends no query.
        if (!$first instanceof Uuid) {
            return;
        }

        $this->addHistory($this->ledger->readOfKindsFrom($first, LedgerEventKind::UsageRecorded, ...RoundPayloads::REVIEWER_ROWS), array_fill_keys($rounds, true));
    }

    // Only reviewer and usage rows, each once, because they are read after the cards were placed, and a judge's call or a close read then would move a card the counts already placed. Only the rows of the cards' rounds and of their calls, because the read also returns every other round's rows since the oldest start, and pricing goes through every usage row it is given; a call is the cards' when a row names it with one of their rounds, and that row comes before the call's settled row, which names only the call.
    /**
     * @param array<string, true> $rounds
     */
    private function addHistory(RecordedEvents $events, array $rounds): void
    {
        foreach ($events as $recorded) {
            if ($this->isOfTheCards($recorded, $rounds)) {
                $this->addOnce($recorded);
            }
        }
    }

    /**
     * @param array<string, true> $rounds
     */
    private function isOfTheCards(RecordedEvent $recorded, array $rounds): bool
    {
        [$round, $call] = $this->namesOf($recorded);

        if (null === $round || !isset($rounds[$round])) {
            return null !== $call && isset($this->cardCalls[$call]);
        }

        if (null !== $call) {
            $this->cardCalls[$call] = true;
        }

        return true;
    }

    private function addOnce(RecordedEvent $recorded): void
    {
        $id = $recorded->id->toRfc4122();

        if (!isset($this->historyAdded[$id]) && in_array($recorded->event->kind, [...RoundPayloads::REVIEWER_ROWS, LedgerEventKind::UsageRecorded], true)) {
            $this->historyAdded[$id] = true;
            $this->rounds->add($recorded);
        }
    }

    // Decoded as plain JSON for the two names alone, because turning every other round's row into its payload class cost more than the pricing it spares; a kept row is still read through RoundPayloads, which skips one that does not deserialize.
    /**
     * @return array{?string, ?string}
     */
    private function namesOf(RecordedEvent $recorded): array
    {
        $payload = json_decode($recorded->event->payload, true);

        if (!is_array($payload)) {
            return [null, null];
        }

        return [is_string($payload['round'] ?? null) ? $payload['round'] : null, is_string($payload['call'] ?? null) ? $payload['call'] : null];
    }
}
