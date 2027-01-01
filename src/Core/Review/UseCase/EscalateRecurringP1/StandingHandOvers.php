<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\EscalateRecurringP1;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\EscalationStillPending;
use Intakt\Core\Review\Contract\RecordedIdentityMalformed;
use Intakt\Core\Review\Contract\RecurringP1HandedOver;
use Intakt\Core\Review\Contract\TaskHandedOverOnRecurringP1;
use Intakt\Core\Review\Contract\VerdictStepDone;
use Intakt\Core\Review\Domain\ReviewRound;

// Decided on the newest readable judged head, because an opened round judged nothing; only a head first seen after every holding round releases a hand-over.
final readonly class StandingHandOvers
{
    private const int READS = 3;

    public function __construct(
        private Ledger $ledger,
        private LedgerPayloads $payloads,
    ) {
    }

    // Returned, not thrown, so the caller throws it only after reading the change's rounds again.
    /**
     * @param list<ReviewRound> $newestFirst
     *
     * @throws EscalationStillPending
     */
    public function refusalStandingIn(array $newestFirst, string $change): ?TaskHandedOverOnRecurringP1
    {
        $heads = $this->headsOf($newestFirst);

        $events = $this->settledEventsOf($heads);

        // Refused either way, because a moving change shows no released state; only one with a hand-over names it.
        if (null === $events && [] === $this->handOversIn($this->eventsOf($heads))) {
            throw EscalationStillPending::of($change);
        }

        $old = array_column(array_map(static fn (ReviewRound $round): array => [$round->id()->toRfc4122(), $round->change() !== ChangeAddress::canonical($round->change())], $newestFirst), 1, 0);

        return null === $events || $this->standIn($heads, $events, $old) ? TaskHandedOverOnRecurringP1::of($change) : null;
    }

    // True when any round on the round's head was handed over for any key, so no other P1 of it escalates.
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

    // Two reads with the same number of events are one state, because the ledger only appends; null when the change keeps moving.
    /**
     * @param array<string, mixed> $rounds
     *
     * @return list<VerdictStepDone|RecurringP1HandedOver>|null
     */
    private function settledEventsOf(array $rounds): ?array
    {
        $events = $this->eventsOf($rounds);

        for ($read = 1; $read < self::READS; ++$read) {
            $again = $this->eventsOf($rounds);

            if (count($again) === count($events)) {
                return $again;
            }

            $events = $again;
        }

        return null;
    }

    // One read for both kinds; only the events of the given rounds, because the ledger holds the events of every round.
    /**
     * @param array<string, mixed> $rounds
     *
     * @return list<VerdictStepDone|RecurringP1HandedOver>
     */
    private function eventsOf(array $rounds): array
    {
        $events = [];

        foreach ($this->ledger->readMentioning(new Mentions(...array_map(strval(...), array_keys($rounds)))) as $recorded) {
            $event = match ($recorded->event->kind) {
                LedgerEventKind::JudgeDone => $this->payloads->of($recorded, VerdictStepDone::class),
                LedgerEventKind::RecurringP1HandedOver => $this->payloads->of($recorded, RecurringP1HandedOver::class),
                default => null,
            };

            if (($event instanceof VerdictStepDone || $event instanceof RecurringP1HandedOver) && array_key_exists($event->round, $rounds)) {
                $events[] = $event;
            }
        }

        return $events;
    }

    /**
     * @param list<VerdictStepDone|RecurringP1HandedOver> $events
     *
     * @return array<int, RecurringP1HandedOver>
     */
    private function handOversIn(array $events): array
    {
        return array_filter($events, static fn (object $event): bool => $event instanceof RecurringP1HandedOver);
    }

    /**
     * @param array<string, ?string>                      $heads
     * @param list<VerdictStepDone|RecurringP1HandedOver> $events
     * @param array<string, bool>                         $old
     */
    private function standIn(array $heads, array $events, array $old): bool
    {
        $handOvers = $this->handOversIn($events);

        if ([] === $handOvers) {
            return false;
        }

        $heads = $this->headsAsDecided($heads, $events);
        $flagged = $this->flaggedIn($events);
        $newestReadable = array_find_key($heads, static fn (?string $head, string $id): bool => null !== $head && isset($flagged[$id]));

        // Refused, because without a readable judged head, or with a round under an old spelling on it, nothing shows the release.
        if (null === $newestReadable || array_any(array_keys($this->roundsOnTheHeadOf($newestReadable, $heads)), static fn (string $id): bool => $old[$id])) {
            return true;
        }

        $position = array_flip(array_keys($heads));
        $firstOnItsHead = max($position[$newestReadable], ...array_values(array_intersect_key($position, $this->roundsOnTheHeadOf($newestReadable, $heads))));

        // A judged round flagging a handed-over key holds like a handed-over round, because a head at or before it fixes nothing.
        $holding = array_filter($flagged, fn (array $keys): bool => $this->handedOverIn($keys, $handOvers));

        // Standing while a round flagging a handed-over key lies under an old spelling, because such rounds show no order.
        if (array_any(array_keys($holding), static fn (string $id): bool => $old[$id] ?? false)) {
            return true;
        }

        // A handed-over head also holds as the latest head, because a newer head released only itself.
        $latest = $this->roundsOnTheHeadOf(array_key_first($heads), $heads);

        return array_any($handOvers, static fn (RecurringP1HandedOver $handOver): bool => $firstOnItsHead >= $position[$handOver->round] || isset($latest[$handOver->round]))
            || array_any($holding, static fn (array $keys, string $id): bool => $firstOnItsHead >= $position[$id]);
    }

    // A head with a kept decision counts as the head that decision was made on, through every clean merge in a row, because merging main in fixes nothing and nobody judged it anew. Null when that head cannot be read, because nothing then shows that it is a newer one.
    /**
     * @param array<string, ?string>                      $heads
     * @param list<VerdictStepDone|RecurringP1HandedOver> $events
     *
     * @return array<string, ?string>
     */
    private function headsAsDecided(array $heads, array $events): array
    {
        $before = [];

        foreach ($events as $event) {
            $merged = $event instanceof VerdictStepDone && null !== $event->keptFrom ? $heads[$event->round] : null;

            if ($event instanceof VerdictStepDone && null !== $merged) {
                $before[$merged] = $heads[$event->keptFrom] ?? null;
            }
        }

        return array_map(static function (?string $head) use ($before): ?string {
            while (null !== $head && array_key_exists($head, $before)) {
                $head = $before[$head];
            }

            return $head;
        }, $heads);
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

    /**
     * @param list<VerdictStepDone|RecurringP1HandedOver> $events
     *
     * @return array<string, array<string, true>>
     */
    private function flaggedIn(array $events): array
    {
        $flagged = [];

        foreach ($events as $event) {
            if ($event instanceof VerdictStepDone) {
                $flagged[$event->round] = $this->keysOf($event);
            }
        }

        return $flagged;
    }

    // Only act entries with a key, as the recording reads them, because a P1 naming no regular file gets none.
    /**
     * @return array<string, true>
     */
    private function keysOf(VerdictStepDone $done): array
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
     * @param array<string, true>               $keys
     * @param array<int, RecurringP1HandedOver> $handOvers
     */
    private function handedOverIn(array $keys, array $handOvers): bool
    {
        return array_any($handOvers, static fn (RecurringP1HandedOver $handOver): bool => isset($keys[$handOver->key]));
    }
}
