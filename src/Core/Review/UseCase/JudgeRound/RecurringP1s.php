<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\JudgeRound;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\EarlierRound;
use Intakt\Core\Review\Contract\JudgeDone;
use Intakt\Core\Review\Contract\RecordedIdentityMalformed;
use Intakt\Core\Review\Contract\RecurringP1Found;
use Intakt\Core\Review\Contract\RecurringP1HandedOver;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;

// A round's events are decided only once no earlier round of the change waits for its judging, because an event is never taken back and an earlier round judged later could be the first to flag the place; only a waiting round delays settlement, because a round with no end state that releases it (collecting, failed, parked) would otherwise hold the change forever.
final readonly class RecurringP1s
{
    private const int HEADS_BEFORE_HAND_OVER = 2;

    public function __construct(
        private ReviewRounds $rounds,
        private Ledger $ledger,
        private LedgerPayloads $payloads,
        private FailedJudgings $failedJudgings,
    ) {
    }

    // Under the change's lock after the round's judge_done is appended; over every settled round, because judging an earlier round can settle later ones. Recurrences and hand-overs come from one read, so a round parked between two reads cannot settle a third head for one and not the other.
    public function judgingOf(ReviewRound $round): RecurringP1Judging
    {
        $ofChange = $this->oldestFirst($round);
        $rounds = $this->headsOf($ofChange);
        $flagged = $this->flagged($rounds);
        $settled = $this->settled($rounds, $flagged, $this->waiting($ofChange));

        return new RecurringP1Judging($this->foundIn($rounds, $flagged, $settled), $this->handOversIn($ofChange, $flagged, $settled));
    }

    /**
     * @return list<RecurringP1Found>
     */
    public function foundWith(ReviewRound $round): array
    {
        return $this->judgingOf($round)->found;
    }

    // Over every spelling of the change, because a head reviewed under an old spelling is an earlier head of the same task; the rounds left under an old spelling come first, because they predate the canonical sequence.
    /**
     * @return list<ReviewRound>
     */
    private function oldestFirst(ReviewRound $round): array
    {
        return array_reverse($this->rounds->ofEverySpelling($round->project(), $round->change()));
    }

    // Each round's head by its id, in the order the rounds come; a round stored before identities were recorded names no head, so it cannot tell another head from its own and is left out.
    /**
     * @param list<ReviewRound> $rounds
     *
     * @return array<string, string>
     */
    private function headsOf(array $rounds): array
    {
        $heads = [];

        foreach ($rounds as $round) {
            try {
                $heads[$round->id()->toRfc4122()] = $round->identity()->commits->head->hash;
            } catch (RecordedIdentityMalformed) {
                continue;
            }
        }

        return $heads;
    }

    // One scan of the judge_done events for every round of the change, because the change's lock is held while it runs; each round's flagged places as finding id by P1 key.
    /**
     * @param array<string, string> $rounds
     *
     * @return array<string, array<string, string>>
     */
    private function flagged(array $rounds): array
    {
        $flagged = [];

        foreach ($this->ledger->readOfKind(LedgerEventKind::JudgeDone) as $recorded) {
            $done = $this->payloads->of($recorded, JudgeDone::class);

            if ($done instanceof JudgeDone && isset($rounds[$done->round])) {
                $flagged[$done->round] = $this->placesOf($done);
            }
        }

        return $flagged;
    }

    // Only a complete round with reported findings whose judging has not failed, because its judging or its recorded failure ends the wait; a round completed before migration Version20261101120000 kept no reported findings and was never queued, and a collecting round may never complete.
    /**
     * @param list<ReviewRound> $rounds
     *
     * @return array<string, true>
     */
    private function waiting(array $rounds): array
    {
        $failed = $this->failedJudgings->failedRounds();
        $waiting = [];

        foreach ($rounds as $round) {
            $id = $round->id()->toRfc4122();

            if (RoundState::Complete === $round->state() && null !== $round->reportedFindingsJson() && !isset($failed[$id])) {
                $waiting[$id] = true;
            }
        }

        return $waiting;
    }

    // Only the rounds up to the first one still waiting for its judging, because only for these the first round that flagged a place is final; any other round without a judge_done flags nothing and holds up no later round.
    /**
     * @param array<string, string>                $rounds
     * @param array<string, array<string, string>> $flagged
     * @param array<string, true>                  $waiting
     *
     * @return array<string, string>
     */
    private function settled(array $rounds, array $flagged, array $waiting): array
    {
        $settled = [];

        foreach ($rounds as $id => $head) {
            if (isset($flagged[$id])) {
                $settled[$id] = $head;
            } elseif (isset($waiting[$id])) {
                break;
            }
        }

        return $settled;
    }

    /**
     * @param array<string, string>                $rounds
     * @param array<string, array<string, string>> $flagged
     * @param array<string, string>                $settled
     *
     * @return list<RecurringP1Found>
     */
    private function foundIn(array $rounds, array $flagged, array $settled): array
    {
        $recorded = $this->recorded($rounds);
        $found = [];

        foreach ($this->keysIn(array_intersect_key($flagged, $settled)) as $key) {
            array_push($found, ...$this->recurrencesOf($key, $settled, $flagged));
        }

        return array_values(array_filter($found, static fn (RecurringP1Found $recurrence): bool => !isset($recorded[$recurrence->round][$recurrence->key])));
    }

    // Over the whole change, because an earlier head judged late makes a head judged before it the third; heads count in the order of their first flagging round, each handed over once. Covered rounds are decided by head over every key, recorded or due, because a head handed over for one P1 gets no reuse or escalation for another.
    /**
     * @param list<ReviewRound>                    $ofChange
     * @param array<string, array<string, string>> $flagged
     * @param array<string, string>                $settled
     */
    private function handOversIn(array $ofChange, array $flagged, array $settled): RecurringP1HandOvers
    {
        $rounds = $this->headsOf($ofChange);
        $old = array_filter(array_column(array_map(static fn (ReviewRound $round): array => [$round->id()->toRfc4122(), $round->change()], $ofChange), 1, 0), static fn (string $change): bool => $change !== ChangeAddress::canonical($change));
        $handedOver = $this->handedOver($rounds);
        $due = [];
        $coveredHeads = array_replace([], ...array_values($handedOver));

        foreach ($this->keysIn(array_intersect_key($flagged, $settled)) as $key) {
            $flagging = array_filter($settled, static fn (string $id): bool => isset($flagged[$id][$key]), ARRAY_FILTER_USE_KEY);
            $firsts = $this->firstRoundsOf($flagging);
            $from = $this->handedOverFrom($firsts, $old);
            $earlier = array_values(array_slice($firsts, 0, $from));

            foreach (array_slice($firsts, $from, null, true) as $head => $first) {
                $coveredHeads[$head] = true;

                if (!isset($handedOver[$key][$head])) {
                    $due[] = new RecurringP1HandedOver($first, $flagged[$first][$key], $key, array_map(static fn (string $round): EarlierRound => new EarlierRound($round), $earlier));
                }

                $earlier[] = $first;
            }
        }

        $covered = array_filter($rounds, static fn (string $head): bool => isset($coveredHeads[$head]));

        return new RecurringP1HandOvers($due, array_fill_keys(array_map(strval(...), array_keys($covered)), true));
    }

    // Only act entries with a key, because a P1 that names no regular file gets none and is judged again; a row written before keys were recorded holds none.
    /**
     * @return array<string, string>
     */
    private function placesOf(JudgeDone $done): array
    {
        $places = [];

        foreach ($done->act as $id) {
            $key = $done->p1Keys->keyOf($id);

            if (null !== $key) {
                $places[$key] ??= $id;
            }
        }

        return $places;
    }

    /**
     * @param array<string, string> $rounds
     *
     * @return array<string, array<string, true>>
     */
    private function recorded(array $rounds): array
    {
        $recorded = [];

        foreach ($this->ledger->readOfKind(LedgerEventKind::RecurringP1Found) as $row) {
            $found = $this->payloads->of($row, RecurringP1Found::class);

            if ($found instanceof RecurringP1Found && isset($rounds[$found->round])) {
                $recorded[$found->round][$found->key] = true;
            }
        }

        return $recorded;
    }

    /**
     * @param array<string, array<string, string>> $flagged
     *
     * @return list<string>
     */
    private function keysIn(array $flagged): array
    {
        $keys = [];

        foreach ($flagged as $places) {
            $keys += $places;
        }

        return array_map(strval(...), array_keys($keys));
    }

    // Every round on another head than the first one that flagged the key, because a round on the first head flags it again on code that may not have moved; the caller leaves out the ones recorded already.
    /**
     * @param array<string, string>                $rounds
     * @param array<string, array<string, string>> $flagged
     *
     * @return list<RecurringP1Found>
     */
    private function recurrencesOf(string $key, array $rounds, array $flagged): array
    {
        $flagging = array_filter($rounds, static fn (string $id): bool => isset($flagged[$id][$key]), ARRAY_FILTER_USE_KEY);
        $first = (string) array_key_first($flagging);
        $found = [];

        foreach ($flagging as $id => $head) {
            if ($head !== $flagging[$first]) {
                $found[] = new RecurringP1Found($id, $flagged[$id][$key], $key, $first);
            }
        }

        return $found;
    }

    // The heads already handed over, by key, read from the ledger, because a redelivered judging or a later round on the head must not hand it over twice.
    /**
     * @param array<string, string> $rounds
     *
     * @return array<string, array<string, true>>
     */
    private function handedOver(array $rounds): array
    {
        $handedOver = [];

        foreach ($this->ledger->readOfKind(LedgerEventKind::RecurringP1HandedOver) as $row) {
            $event = $this->payloads->of($row, RecurringP1HandedOver::class);

            if ($event instanceof RecurringP1HandedOver && isset($rounds[$event->round])) {
                $handedOver[$event->key][$rounds[$event->round]] = true;
            }
        }

        return $handedOver;
    }

    /**
     * @param array<string, string> $flagging
     *
     * @return array<string, string>
     */
    private function firstRoundsOf(array $flagging): array
    {
        $firsts = [];

        foreach ($flagging as $id => $head) {
            $firsts[$head] ??= $id;
        }

        return $firsts;
    }

    // From the first head when first rounds lie under two old spellings, because then the third head is unknown.
    /**
     * @param array<string, string> $firsts
     * @param array<string, string> $old
     */
    private function handedOverFrom(array $firsts, array $old): int
    {
        $unknown = count($firsts) > self::HEADS_BEFORE_HAND_OVER && count(array_unique(array_intersect_key($old, array_flip($firsts)))) > 1;

        return $unknown ? 0 : self::HEADS_BEFORE_HAND_OVER;
    }
}
