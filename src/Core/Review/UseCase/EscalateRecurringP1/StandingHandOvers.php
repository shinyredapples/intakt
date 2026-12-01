<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\EscalateRecurringP1;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Review\Contract\JudgeDone;
use Intakt\Core\Review\Contract\RecordedIdentityMalformed;
use Intakt\Core\Review\Contract\RecurringP1HandedOver;
use Intakt\Core\Review\Contract\TaskHandedOverOnRecurringP1;
use Intakt\Core\Review\Domain\ReviewRound;

// Decided on the newest readable head of the change that has a finished judging, because a round that is only opened on a newer head (a merge of main is enough) has judged nothing and must not lift the refusal: a head whose rounds are collecting, waiting, failed or parked is skipped. Only a judged round on a head first seen after the handed-over round that no longer flags the key releases a hand-over.
final readonly class StandingHandOvers
{
    public function __construct(
        private Ledger $ledger,
        private LedgerPayloads $payloads,
    ) {
    }

    // Returned, not thrown, so the caller throws it only after reading the change's rounds again: a refusal decided on a list a newer judged head has since outgrown must not stand.
    /**
     * @param list<ReviewRound> $newestFirst
     */
    public function refusalStandingIn(array $newestFirst, string $change): ?TaskHandedOverOnRecurringP1
    {
        return [] !== $newestFirst && $this->standIn($this->headsOf($newestFirst)) ? TaskHandedOverOnRecurringP1::of($change) : null;
    }

    // True when the round's head was handed over for any key, in any round of the change on that head, because the hand-over is written for the head's first flagging round, a queued escalation of the head must find it, and a head handed over for one P1 gets no escalation work for another.
    /**
     * @param list<ReviewRound> $ofChange
     */
    public function coverHeadOf(ReviewRound $round, array $ofChange): bool
    {
        $heads = $this->headsOf([$round, ...$ofChange]);
        $onItsHead = $this->roundsOnTheHeadOf($round->id()->toRfc4122(), $heads);

        return array_any($this->eventsOf($onItsHead), static fn (object $event): bool => $event instanceof RecurringP1HandedOver);
    }

    // Null for a round stored before identities were recorded, so it shares no head with another round.
    /**
     * @param list<ReviewRound> $rounds
     *
     * @return array<string, ?string>
     */
    private function headsOf(array $rounds): array
    {
        $heads = [];

        foreach ($rounds as $round) {
            try {
                $heads[$round->id()->toRfc4122()] = $round->identity()->commits->head->hash;
            } catch (RecordedIdentityMalformed) {
                $heads[$round->id()->toRfc4122()] = null;
            }
        }

        return $heads;
    }

    /**
     * @param array<string, ?string> $heads
     */
    private function standIn(array $heads): bool
    {
        $events = $this->eventsOf($heads);
        $handOvers = array_filter($events, static fn (object $event): bool => $event instanceof RecurringP1HandedOver);

        if ([] === $handOvers) {
            return false;
        }

        $flagged = $this->flaggedIn($events);
        $newestReadable = array_find_key($heads, static fn (?string $head, string $id): bool => null !== $head && isset($flagged[$id]));

        if (null === $newestReadable) {
            return true;
        }

        $onItsHead = $this->roundsOnTheHeadOf($newestReadable, $heads);
        $stillFlagged = $this->keysFlaggedIn($onItsHead, $flagged);
        $position = array_flip(array_keys($heads));
        $firstOnItsHead = max($position[$newestReadable], ...array_values(array_intersect_key($position, $onItsHead)));

        // A judged round whose head cannot be read still names the keys it flags. One that flags a handed-over key keeps or restores the hand-over until a head first seen after it is judged without the key, because it may be on any head; one that flags none neither releases nor restores anything, and the newest judged round with a readable head decides. Without any readable judged head the hand-over stands.
        $flaggingUnread = array_filter($flagged, fn (array $keys, string $id): bool => null === $heads[$id] && $this->handedOverIn($keys, $handOvers), ARRAY_FILTER_USE_BOTH);

        // A head that already had a round at or before the handed-over one never releases it, clean or not, since returning to an earlier commit fixes nothing; also by key, because a newer head can be judged and flag the key again before its own hand-over is written (an earlier round still waits for its judging), and that head has not fixed the P1 either.
        return $this->handedOverIn($stillFlagged, $handOvers)
            || array_any($handOvers, static fn (RecurringP1HandedOver $handOver): bool => $firstOnItsHead >= $position[$handOver->round])
            || array_any($flaggingUnread, static fn (array $keys, string $id): bool => $firstOnItsHead >= $position[$id]);
    }

    /**
     * @param array<string, ?string> $heads
     *
     * @return array<string, true>
     */
    private function roundsOnTheHeadOf(string $round, array $heads): array
    {
        $head = $heads[$round];
        $onHead = [$round => true];

        foreach ($heads as $id => $other) {
            if (null !== $head && $other === $head) {
                $onHead[$id] = true;
            }
        }

        return $onHead;
    }

    // One read of the ledger for both kinds, so the judged rounds and the hand-overs are of one moment; only the events of the given rounds, because the ledger holds the events of every round.
    /**
     * @param array<string, mixed> $rounds
     *
     * @return list<JudgeDone|RecurringP1HandedOver>
     */
    private function eventsOf(array $rounds): array
    {
        $events = [];

        foreach ($this->ledger->readMentioning(new Mentions(...array_map(strval(...), array_keys($rounds)))) as $recorded) {
            $event = match ($recorded->event->kind) {
                LedgerEventKind::JudgeDone => $this->payloads->of($recorded, JudgeDone::class),
                LedgerEventKind::RecurringP1HandedOver => $this->payloads->of($recorded, RecurringP1HandedOver::class),
                default => null,
            };

            if (($event instanceof JudgeDone || $event instanceof RecurringP1HandedOver) && array_key_exists($event->round, $rounds)) {
                $events[] = $event;
            }
        }

        return $events;
    }

    /**
     * @param list<JudgeDone|RecurringP1HandedOver> $events
     *
     * @return array<string, array<string, true>>
     */
    private function flaggedIn(array $events): array
    {
        $flagged = [];

        foreach ($events as $event) {
            if ($event instanceof JudgeDone) {
                $flagged[$event->round] = $this->keysOf($event);
            }
        }

        return $flagged;
    }

    // Only act entries with a key, as the recording of recurrences reads them, because a P1 that names no regular file gets none and is never handed over.
    /**
     * @return array<string, true>
     */
    private function keysOf(JudgeDone $done): array
    {
        $keys = [];

        foreach ($done->act as $id) {
            $key = $done->p1Keys->keyOf($id);

            if (null !== $key) {
                $keys[$key] = true;
            }
        }

        return $keys;
    }

    /**
     * @param array<string, true>                $rounds
     * @param array<string, array<string, true>> $flagged
     *
     * @return array<string, true>
     */
    private function keysFlaggedIn(array $rounds, array $flagged): array
    {
        $keys = [];

        foreach (array_intersect_key($flagged, $rounds) as $ofRound) {
            $keys += $ofRound;
        }

        return $keys;
    }

    /**
     * @param array<string, true>               $keys
     * @param array<int, RecurringP1HandedOver> $handOvers
     */
    private function handedOverIn(array $keys, array $handOvers): bool
    {
        return array_any($handOvers, static fn (RecurringP1HandedOver $handOver): bool => isset($keys[$handOver->key]));
    }
}
