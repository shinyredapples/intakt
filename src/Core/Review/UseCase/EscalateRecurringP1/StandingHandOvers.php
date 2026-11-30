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
use Intakt\Core\Review\Domain\ReviewRound;

// Decided on the newest head of the change that has a finished judging, because a round that is only opened on a newer head (a merge of main is enough) has judged nothing and must not lift the refusal: a head whose rounds are collecting, waiting, failed or parked is skipped. Only a judged round on a newer head that no longer flags the key releases a hand-over.
final readonly class StandingHandOvers
{
    public function __construct(
        private Ledger $ledger,
        private LedgerPayloads $payloads,
    ) {
    }

    /**
     * @param list<ReviewRound> $newestFirst
     */
    public function standIn(array $newestFirst): bool
    {
        $heads = $this->headsOf($newestFirst);
        [$flagged, $handOvers] = $this->judgedAndHandedOver($heads);
        $newestJudged = array_find_key($heads, static fn (?string $head, string $id): bool => isset($flagged[$id]));

        if (null === $newestJudged || [] === $handOvers) {
            return false;
        }

        $onItsHead = $this->roundsOnTheHeadOf((string) $newestJudged, $heads);
        $stillFlagged = $this->keysFlaggedIn($onItsHead, $flagged);

        // Also by key, because a newer head can be judged and flag the key again before its own hand-over is written (an earlier round still waits for its judging), and that head has not fixed the P1 either.
        return array_any($handOvers, static fn (RecurringP1HandedOver $handOver): bool => isset($onItsHead[$handOver->round]) || isset($stillFlagged[$handOver->key]));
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

    // One read of the ledger for both, so the judged rounds and the hand-overs are of one moment; each judged round's flagged P1 keys, and the hand-overs of the change's rounds.
    /**
     * @param array<string, ?string> $heads
     *
     * @return array{array<string, array<string, true>>, list<RecurringP1HandedOver>}
     */
    private function judgedAndHandedOver(array $heads): array
    {
        $flagged = [];
        $handOvers = [];

        if ([] === $heads) {
            return [$flagged, $handOvers];
        }

        foreach ($this->ledger->readMentioning(new Mentions(...array_map(strval(...), array_keys($heads)))) as $recorded) {
            $event = match ($recorded->event->kind) {
                LedgerEventKind::JudgeDone => $this->payloads->of($recorded, JudgeDone::class),
                LedgerEventKind::RecurringP1HandedOver => $this->payloads->of($recorded, RecurringP1HandedOver::class),
                default => null,
            };

            if ($event instanceof JudgeDone && array_key_exists($event->round, $heads)) {
                $flagged[$event->round] = $this->keysOf($event);
            }

            if ($event instanceof RecurringP1HandedOver && array_key_exists($event->round, $heads)) {
                $handOvers[] = $event;
            }
        }

        return [$flagged, $handOvers];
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
}
