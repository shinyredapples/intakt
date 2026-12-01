<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\EscalateRecurringP1;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Review\Contract\ChangeEscalations;
use Intakt\Core\Review\Contract\EscalationOutcome;
use Intakt\Core\Review\Contract\EscalationReviewFailed;
use Intakt\Core\Review\Contract\EscalationStillPending;
use Intakt\Core\Review\Contract\EscalationVerdict;
use Intakt\Core\Review\Contract\EscalationVerdictKept;
use Intakt\Core\Review\Contract\EscalationVerdictReused;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\RecordedIdentityMalformed;
use Intakt\Core\Review\Contract\RecurringP1Found;
use Intakt\Core\Review\Contract\RecurringP1HandedOver;
use Intakt\Core\Review\Contract\TaskHandedOverOnRecurringP1;
use Intakt\Core\Review\Domain\KeptVerdict;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Infrastructure\KeptVerdicts;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Override;

// Read from the ledger by plain code, because the ledger is what a redelivered message must find to settle its round and key, and a reused verdict counts as the review it stands in for.
final readonly class EscalationsOfChange implements ChangeEscalations
{
    private const array KINDS = [
        LedgerEventKind::RecurringP1Found->value => RecurringP1Found::class,
        LedgerEventKind::RecurringP1HandedOver->value => RecurringP1HandedOver::class,
        LedgerEventKind::EscalationReviewed->value => EscalationVerdictKept::class,
        LedgerEventKind::EscalationVerdictReused->value => EscalationVerdictReused::class,
        LedgerEventKind::EscalationFailed->value => EscalationReviewFailed::class,
    ];

    private const int READS = 3;

    public function __construct(
        private ReviewRounds $rounds,
        private KeptVerdicts $verdicts,
        private Ledger $ledger,
        private LedgerPayloads $payloads,
        private StandingHandOvers $handOvers,
    ) {
    }

    #[Override]
    public function outcomeAtLatestHead(string $project, string $change): ?EscalationOutcome
    {
        $ofChange = $this->rounds->ofEverySpelling($project, $change);

        // Read the change's rounds again after both ledger reads, because a round opened on a newer head in between makes a late verdict of the old head no longer the latest head's, a head opened and handed over during the standing read is in neither read, and a change that keeps moving has no settled outcome yet.
        for ($read = 1; $read <= self::READS; ++$read) {
            $latest = array_first($ofChange);

            if (!$latest instanceof ReviewRound) {
                return null;
            }

            $atHead = $this->roundsAtTheHeadOf($latest, $ofChange);
            $events = $this->eventsOf($atHead);
            // After the latest head's read, because a hand-over committed while it was read (with an unjudged round opened on a newer head) must still refuse, and the hand-over of the newest judged head stands while a newer head has only an opened round.
            $refusal = $this->handOvers->refusalStandingIn($ofChange, $change);
            // Count the latest head's events again, because a judging that releases the hand-over during the standing read can also record a recurrence the first read missed; the ledger only appends, so the same count is the same events.
            $eventsNow = count($this->eventsOf($atHead));
            $reread = $this->rounds->ofEverySpelling($project, $change);

            // Only on the same rounds and events, because a refusal decided on a stale list can name a head that a newer judged head has already released, and the refusal and the outcome must come from one state.
            if ([$eventsNow, ...$this->idsOf($reread)] === [count($events), ...$this->idsOf($ofChange)]) {
                return $refusal instanceof TaskHandedOverOnRecurringP1 ? throw $refusal : $this->outcomeIn($events, $change);
            }

            $ofChange = $reread;
        }

        throw EscalationStillPending::of($change);
    }

    // What the ledger holds for the key in that round, so a redelivered or busy message neither asks a model again nor records its outcome twice.
    public function recordedFor(string $round, string $key): EscalationVerdictKept|EscalationVerdictReused|EscalationReviewFailed|null
    {
        foreach ($this->eventsOf([$round => true]) as $event) {
            if (!$event instanceof RecurringP1Found && !$event instanceof RecurringP1HandedOver && $key === $event->key) {
                return $event;
            }
        }

        return null;
    }

    // Asked by the escalation's handlers, because a round can be handed over after its escalation review was queued. By head, not by key: once the head is handed over for one P1, no escalation of another key on it records an outcome or starts a re-review. Over every spelling of the change, as the judging counts its heads.
    public function handedOver(ReviewRound $round): bool
    {
        return $this->handOvers->coverHeadOf($round, $this->rounds->ofEverySpelling($round->project(), $round->change()));
    }

    // Null while nothing is recorded, and for a failed escalation, because a failure must never count as a rejection.
    public function outcomeFor(string $round, string $key): ?EscalationOutcome
    {
        $recorded = $this->recordedFor($round, $key);

        return null === $recorded || $recorded instanceof EscalationReviewFailed ? null : $recorded->outcome;
    }

    // Keyed by finding id, because the ids stay the same across rounds and the reviewer that still holds a finding must see why it was confirmed or rejected.
    /**
     * @return array<string, EscalationVerdict>
     */
    public function ofOpenFindings(ReviewRound $round): array
    {
        $open = array_map(static fn (Finding $finding): string => $finding->id, $this->rounds->openFindingsOf($round));
        $earlier = $this->earlierRoundsOf($round);

        // Nothing read for a first round, because every review asks this and most changes never escalate.
        if ([] === $open || [] === $earlier) {
            return [];
        }

        $kept = array_map($this->verdicts->ofKey(...), $this->keysOf($earlier, $open));

        return array_map(static fn (KeptVerdict $verdict): EscalationVerdict => new EscalationVerdict($verdict->outcome, $verdict->reasons), array_filter($kept));
    }

    // Every round of the change on the latest round's head, in every spelling, because a rejection's re-review is a newer round on the same head and must not hide a confirmation of the round before it.
    /**
     * @param list<ReviewRound> $ofChange
     *
     * @return array<string, true>
     */
    private function roundsAtTheHeadOf(ReviewRound $latest, array $ofChange): array
    {
        $head = $this->headOf($latest);
        $rounds = [$latest->id()->toRfc4122() => true];

        foreach ($ofChange as $round) {
            if (null !== $head && $this->headOf($round) === $head) {
                $rounds[$round->id()->toRfc4122()] = true;
            }
        }

        return $rounds;
    }

    // Null for a round stored before identities were recorded, so it shares no head with another round.
    private function headOf(ReviewRound $round): ?string
    {
        try {
            return $round->identity()->commits->head->hash;
        } catch (RecordedIdentityMalformed) {
            return null;
        }
    }

    /**
     * @param array<string, true|int> $rounds
     *
     * @return list<RecurringP1Found|RecurringP1HandedOver|EscalationVerdictKept|EscalationVerdictReused|EscalationReviewFailed>
     */
    private function eventsOf(array $rounds): array
    {
        $events = [];

        // Only the events naming one of the rounds, because the ledger holds the events of every round.
        foreach ($this->ledger->readMentioning(new Mentions(...array_map(strval(...), array_keys($rounds)))) as $recorded) {
            $class = self::KINDS[$recorded->event->kind->value] ?? null;
            $event = null === $class ? null : $this->payloads->of($recorded, $class);

            if (($event instanceof RecurringP1Found || $event instanceof RecurringP1HandedOver || $event instanceof EscalationVerdictKept || $event instanceof EscalationVerdictReused || $event instanceof EscalationReviewFailed) && isset($rounds[$event->round])) {
                $events[] = $event;
            }
        }

        return $events;
    }

    /**
     * @param list<ReviewRound> $rounds
     *
     * @return list<string>
     */
    private function idsOf(array $rounds): array
    {
        return array_map(static fn (ReviewRound $round): string => $round->id()->toRfc4122(), $rounds);
    }

    /**
     * @param list<RecurringP1Found|RecurringP1HandedOver|EscalationVerdictKept|EscalationVerdictReused|EscalationReviewFailed> $events
     */
    private function outcomeIn(array $events, string $change): ?EscalationOutcome
    {
        $this->refuseWhenHandedOver($events, $change);
        $this->refuseWhilePending($events, $change);
        $outcomes = array_map(static fn (EscalationVerdictKept|EscalationVerdictReused $escalation): EscalationOutcome => $escalation->outcome, $this->verdictsIn($events));

        return in_array(EscalationOutcome::Confirmed, $outcomes, true) ? EscalationOutcome::Confirmed : array_first($outcomes);
    }

    // Before any outcome, because a head handed over goes to the Maintainer whatever an escalation of it answered, and a recurrence it covers waits for no escalation review.
    /**
     * @param list<RecurringP1Found|RecurringP1HandedOver|EscalationVerdictKept|EscalationVerdictReused|EscalationReviewFailed> $events
     */
    private function refuseWhenHandedOver(array $events, string $change): void
    {
        if (array_any($events, static fn (object $event): bool => $event instanceof RecurringP1HandedOver)) {
            throw TaskHandedOverOnRecurringP1::of($change);
        }
    }

    // A recurrence without a reviewed, reused or failed escalation is still queued, so its outcome is not known yet and is never read as no escalation.
    /**
     * @param list<RecurringP1Found|RecurringP1HandedOver|EscalationVerdictKept|EscalationVerdictReused|EscalationReviewFailed> $events
     */
    private function refuseWhilePending(array $events, string $change): void
    {
        $settled = [];

        foreach ($events as $event) {
            if (!$event instanceof RecurringP1Found) {
                $settled[$event->round][$event->key] = true;
            }
        }

        foreach ($events as $event) {
            if ($event instanceof RecurringP1Found && !isset($settled[$event->round][$event->key])) {
                throw EscalationStillPending::of($change);
            }
        }
    }

    /**
     * @param list<RecurringP1Found|RecurringP1HandedOver|EscalationVerdictKept|EscalationVerdictReused|EscalationReviewFailed> $events
     *
     * @return list<EscalationVerdictKept|EscalationVerdictReused>
     */
    private function verdictsIn(array $events): array
    {
        return array_values(array_filter($events, static fn (object $event): bool => $event instanceof EscalationVerdictKept || $event instanceof EscalationVerdictReused));
    }

    // Each earlier round's number by its id, because the newest recurrence of a finding is the one of the highest round, not the last one appended.
    /**
     * @return array<string, int>
     */
    private function earlierRoundsOf(ReviewRound $round): array
    {
        $earlier = array_values(array_filter($this->rounds->ofChange($round), static fn (ReviewRound $other): bool => $other->number() < $round->number()));

        return array_combine(
            array_map(static fn (ReviewRound $other): string => $other->id()->toRfc4122(), $earlier),
            array_map(static fn (ReviewRound $other): int => $other->number(), $earlier),
        );
    }

    // The finding's latest recurrence decides, because a finding whose files changed recurs under a new key, and a verdict on the old code must not stand for the new one while its own escalation is queued or failed. Latest by round number, because a judging of an older round can finish and append after a newer one.
    /**
     * @param array<string, int> $rounds
     * @param list<string>       $open
     *
     * @return array<string, string>
     */
    private function keysOf(array $rounds, array $open): array
    {
        $recurrences = array_filter($this->eventsOf($rounds), static fn (object $event): bool => $event instanceof RecurringP1Found && in_array($event->finding, $open, true));
        usort($recurrences, static fn (RecurringP1Found $one, RecurringP1Found $other): int => $rounds[$one->round] <=> $rounds[$other->round]);

        return array_column($recurrences, 'key', 'finding');
    }
}
