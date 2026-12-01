<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\JudgeRound;

use Intakt\Core\Review\Contract\EscalationVerdictReused;
use Intakt\Core\Review\Contract\JudgeDoneFinding;
use Intakt\Core\Review\Contract\RecurringP1Found;
use Intakt\Core\Review\Domain\KeptVerdict;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Infrastructure\KeptVerdicts;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\EscalateRecurringP1;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\RecordFailedEscalation;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Core\Review\UseCase\RunReviewRound\RoundLedger;
use Symfony\Component\Messenger\MessageBusInterface;

// Called in the judging's transaction, under the round's and the change's locks, so a recurrence, the reuse of its kept verdict and its queued escalation review commit with the judge_done or the recorded failure that shows them.
final readonly class RecordRecurringP1s
{
    public function __construct(
        private RecurringP1s $recurringP1s,
        private KeptVerdicts $verdicts,
        private RoundLedger $ledger,
        private MessageBusInterface $commands,
        private RoundLedgerReading $judged,
    ) {
    }

    // A recurrence on a head handed over for any key, recorded or due in this judging, gets no reuse and no escalation review, because two heads already went through that route and a P1 came back; the hand-over is what stops the next build, and a P1 with no key never gets here.
    public function of(ReviewRound $round): void
    {
        $judging = $this->recurringP1s->judgingOf($round);
        $handOvers = $judging->handOvers;

        foreach ($judging->found as $found) {
            $this->ledger->recurringP1Found($found);

            if (!$handOvers->covers($found)) {
                $this->reuseOrEscalate($found);
            }
        }

        foreach ($handOvers->due as $handedOver) {
            $this->ledger->recurringP1HandedOver($handedOver);
        }
    }

    // Only on an exact key, because the key holds the text and every named file as it was reviewed, so a verdict is never reused on edited code; without a kept verdict the finding alone is queued for the escalation review, which runs after this transaction, because no model is asked under the judging's locks.
    private function reuseOrEscalate(RecurringP1Found $found): void
    {
        $kept = $this->verdicts->ofKey($found->key);

        if ($kept instanceof KeptVerdict) {
            $this->ledger->escalationVerdictReused(new EscalationVerdictReused($found->round, $found->finding, $found->key, $kept->outcome, $kept->round));

            return;
        }

        $this->escalate($found, $this->codeHashOf($found));
    }

    // The hash the recurring round's judge_done recorded while its checkout existed, so a recurrence that the judging of an earlier round unlocks for a later round, whose checkout is gone, is settled too; null for a row written before the hash was recorded.
    private function codeHashOf(RecurringP1Found $found): ?string
    {
        $findings = $this->judged->judgeDoneOf($found->round)->findings ?? [];

        return array_find($findings, static fn (JudgeDoneFinding $finding): bool => $finding->id === $found->finding)?->codeHash;
    }

    // With the record of its failure as its failure stamp, so an escalation parked for good ends in escalation_failed and its change is no longer pending.
    private function escalate(RecurringP1Found $found, ?string $codeHash): void
    {
        $escalation = new EscalateRecurringP1($found->round, $found->finding, $found->key, $codeHash);

        $this->commands->dispatch($escalation, [RecordFailedEscalation::onFailureOf($escalation)]);
    }
}
