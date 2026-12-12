<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\EscalateRecurringP1;

use Closure;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\RecordedEvents;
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
use Intakt\Core\Review\Contract\TaskHandedOverAtReviewBudget;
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
        private BudgetHandOvers $budgetHandOvers,
    ) {
    }

    #[Override]
    public function outcomeAtLatestHead(string $project, string $change): ?EscalationOutcome
    {
        $settled = $this->settledAtLatestHead(
            $project,
            $change,
            fn (ReviewRound $latest, array $ofChange, RecordedEvents $mentions): array => [
                $this->handOvers->refusalStandingIn($ofChange, $change) ?? $this->budgetHandOvers->refusalIn($this->roundsAtTheHeadOf($latest, $ofChange), $mentions, $change),
                $this->eventsOf($this->roundsAtTheHeadOf($latest, $ofChange), $mentions),
            ],
            // A change that keeps moving releases no hand-over.
            static fn (array $last): never => throw $last[0] ?? EscalationStillPending::of($change),
        );

        if (null === $settled) {
            return null;
        }

        [$refusal, $events] = $settled;

        return null === $refusal ? $this->outcomeIn($events, $change) : throw $refusal;
    }

    // Only while the latest round is on the head the caller names, because a newer head releases the hand-over; settled as the outcome is, because a round opened on the checked head after the rounds were read records its hand-over under an id the ledger read would not name.
    #[Override]
    public function handedOverAtReviewBudget(string $project, string $change, string $head): bool
    {
        return $this->settledAtLatestHead(
            $project,
            $change,
            // Pending, as the recurring-P1 check is, because a latest round whose head cannot be read may be on the head the budget handed over.
            fn (ReviewRound $latest, array $ofChange, RecordedEvents $mentions): bool => $head === ($this->headOf($latest) ?? throw EscalationStillPending::of($change))
                && $this->budgetHandOvers->refusalIn($this->roundsAtTheHeadOf($latest, $ofChange), $mentions, $change) instanceof TaskHandedOverAtReviewBudget,
            // Refused, never accepted, because the hand-over of a change that keeps moving may be the one still being recorded.
            static fn (): never => throw EscalationStillPending::of($change),
        ) ?? false;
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

    // For the escalation's handlers, because a round can be handed over after its escalation was queued.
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

    /**
     * @param list<ReviewRound> $rounds
     *
     * @return list<string>
     */
    private function idsOf(array $rounds): array
    {
        return array_map(static fn (ReviewRound $round): string => $round->id()->toRfc4122(), $rounds);
    }

    // The rounds are read again after the ledger, and the answer counts only when nothing naming the change's rounds was appended and no round opened, because a head opened meanwhile is in no read and every answer must come from one state. Null for a change without rounds.
    /**
     * @template T
     *
     * @param Closure(ReviewRound, list<ReviewRound>, RecordedEvents): T $answer
     * @param Closure(T): never                                          $unsettled
     *
     * @return T|null
     */
    private function settledAtLatestHead(string $project, string $change, Closure $answer, Closure $unsettled): mixed
    {
        $ofChange = $this->rounds->ofEverySpelling($project, $change);

        for ($read = 1;; ++$read) {
            $latest = array_first($ofChange);

            if (!$latest instanceof ReviewRound) {
                return null;
            }

            $mentions = $this->ledger->readMentioning(new Mentions(...$this->idsOf($ofChange)));
            $answered = $answer($latest, $ofChange, $mentions);
            $recount = iterator_count($this->ledger->readMentioning(new Mentions(...$this->idsOf($ofChange))));
            $reread = $this->rounds->ofEverySpelling($project, $change);

            if ([$recount, ...$this->idsOf($reread)] === [iterator_count($mentions), ...$this->idsOf($ofChange)]) {
                return $answered;
            }

            if (self::READS === $read) {
                $unsettled($answered);
            }

            $ofChange = $reread;
        }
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
    private function eventsOf(array $rounds, ?RecordedEvents $read = null): array
    {
        $events = [];

        // Only the events naming one of the rounds, because the ledger holds the events of every round.
        foreach ($read ?? $this->ledger->readMentioning(new Mentions(...array_map(strval(...), array_keys($rounds)))) as $recorded) {
            $class = self::KINDS[$recorded->event->kind->value] ?? null;
            $event = null === $class ? null : $this->payloads->of($recorded, $class);

            if (($event instanceof RecurringP1Found || $event instanceof RecurringP1HandedOver || $event instanceof EscalationVerdictKept || $event instanceof EscalationVerdictReused || $event instanceof EscalationReviewFailed) && isset($rounds[$event->round])) {
                $events[] = $event;
            }
        }

        return $events;
    }

    /**
     * @param list<RecurringP1Found|RecurringP1HandedOver|EscalationVerdictKept|EscalationVerdictReused|EscalationReviewFailed> $events
     */
    private function outcomeIn(array $events, string $change): ?EscalationOutcome
    {
        $this->refuseWhilePending($events, $change);
        $outcomes = array_map(static fn (EscalationVerdictKept|EscalationVerdictReused $escalation): EscalationOutcome => $escalation->outcome, $this->verdictsIn($events));

        return in_array(EscalationOutcome::Confirmed, $outcomes, true) ? EscalationOutcome::Confirmed : array_first($outcomes);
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
