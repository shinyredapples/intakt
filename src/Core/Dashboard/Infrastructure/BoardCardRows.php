<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use DateTimeImmutable;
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

    // A reviewer's start by its round, the subject it is appended with, so another round's starts are never read; the kinds appended without a subject (the other reviewer rows and usage) by kind from the oldest start among the cards' rounds on, because every row of a round, a settled call's row naming only its call too, is appended after that start, so no older row is read, while a search of the payload text compared every older row as well.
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

        $wanted = array_fill_keys($rounds, true);
        $starts = $this->kept($this->startsOf($rounds), $wanted);
        $rest = $this->kept($this->ledger->readOfKindsFrom($first, LedgerEventKind::UsageRecorded, ...self::unsubjectedReviewerRows()), $wanted);

        foreach ($this->inAppendOrder($starts, $rest) as $recorded) {
            $this->addOnce($recorded);
        }
    }

    // Every reviewer row but the start, because RoundLedger appends the start with its round as the subject and the others without one.
    /**
     * @return list<LedgerEventKind>
     */
    private static function unsubjectedReviewerRows(): array
    {
        return array_values(array_filter(RoundPayloads::REVIEWER_ROWS, static fn (LedgerEventKind $kind): bool => LedgerEventKind::ReviewerStarted !== $kind));
    }

    // Starts stored before the ledger had a subject lack one, as on the review page (LedgerReviewPages::startedReviewerOf()), so that set stops growing at the upgrade and is read whole beside the subject reads.
    /**
     * @param list<string> $rounds
     *
     * @return list<RecordedEvent>
     */
    private function startsOf(array $rounds): array
    {
        $about = array_map(fn (string $round): array => [...$this->ledger->readOfKindAbout(LedgerEventKind::ReviewerStarted, $round)], array_values(array_unique($rounds)));

        return array_merge([...$this->ledger->readOfKindWithoutSubject(LedgerEventKind::ReviewerStarted)], ...$about);
    }

    // Only the rows of the cards' rounds and of their calls, because the read by kind also returns every other round's rows since the oldest start, and pricing goes through every usage row it is given; a call is the cards' when a row names it with one of their rounds, and that row comes before the call's settled row, which names only the call.
    /**
     * @param iterable<RecordedEvent> $events
     * @param array<string, true>     $rounds
     *
     * @return list<RecordedEvent>
     */
    private function kept(iterable $events, array $rounds): array
    {
        $kept = [];

        foreach ($events as $recorded) {
            if ($this->isOfTheCards($recorded, $rounds)) {
                $kept[] = $recorded;
            }
        }

        return $kept;
    }

    // The starts put back among the other rows by the time and the time-ordered id they were appended with, keeping each read's own order, because a reviewer restarted after a failure must end running, as in the ledger's order; the starts come from other reads, which return rows in their own order only.
    /**
     * @param list<RecordedEvent> $starts
     * @param list<RecordedEvent> $rest
     *
     * @return list<RecordedEvent>
     */
    private function inAppendOrder(array $starts, array $rest): array
    {
        usort($starts, static fn (RecordedEvent $one, RecordedEvent $other): int => self::placeOf($one) <=> self::placeOf($other));
        $merged = [];

        foreach ($rest as $recorded) {
            while ([] !== $starts && self::placeOf($starts[0]) < self::placeOf($recorded)) {
                $merged[] = array_shift($starts);
            }

            $merged[] = $recorded;
        }

        return [...$merged, ...$starts];
    }

    /**
     * @return array{DateTimeImmutable, string}
     */
    private static function placeOf(RecordedEvent $recorded): array
    {
        return [$recorded->recordedAt, $recorded->id->toBinary()];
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
