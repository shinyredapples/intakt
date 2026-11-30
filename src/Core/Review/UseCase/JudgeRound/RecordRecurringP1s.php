<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\JudgeRound;

use Intakt\Core\Review\Contract\EscalationVerdictReused;
use Intakt\Core\Review\Contract\RecurringP1Found;
use Intakt\Core\Review\Contract\RecurringP1HandedOver;
use Intakt\Core\Review\Domain\KeptVerdict;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Infrastructure\KeptVerdicts;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\EscalateRecurringP1;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\RecordFailedEscalation;
use Intakt\Core\Review\UseCase\RunReviewRound\RoundLedger;
use Symfony\Component\Messenger\MessageBusInterface;

// Called in the judging's transaction, under the round's and the change's locks, so a recurrence, the reuse of its kept verdict and its queued escalation review commit with the judge_done or the recorded failure that shows them.
final readonly class RecordRecurringP1s
{
    private const int HEADS_BEFORE_HAND_OVER = 2;

    public function __construct(
        private RecurringP1s $recurringP1s,
        private KeptVerdicts $verdicts,
        private RoundLedger $ledger,
        private MessageBusInterface $commands,
    ) {
    }

    public function of(ReviewRound $round): void
    {
        foreach ($this->recurringP1s->foundWith($round) as $found) {
            $this->ledger->recurringP1Found($found);
            $this->handOverOrReuseOrEscalate($round, $found);
        }
    }

    // A key flagged on a third head is handed over and gets no reuse and no escalation review, because two heads already went through that route and the same P1 came back; only the round's first on a head hands over, so no later round of that head repeats it, and a P1 with no key never gets here.
    private function handOverOrReuseOrEscalate(ReviewRound $round, RecurringP1Found $found): void
    {
        $earlier = $this->recurringP1s->earlierHeadsOf($round, $found);

        if (count($earlier) >= self::HEADS_BEFORE_HAND_OVER) {
            $this->ledger->recurringP1HandedOver(new RecurringP1HandedOver($found->round, $found->finding, $found->key, $earlier));

            return;
        }

        $this->reuseOrEscalate($found);
    }

    // Only on an exact key, because the key holds the text and every named file as it was reviewed, so a verdict is never reused on edited code; without a kept verdict the finding alone is queued for the escalation review, which runs after this transaction, because no model is asked under the judging's locks.
    private function reuseOrEscalate(RecurringP1Found $found): void
    {
        $kept = $this->verdicts->ofKey($found->key);

        if ($kept instanceof KeptVerdict) {
            $this->ledger->escalationVerdictReused(new EscalationVerdictReused($found->round, $found->finding, $found->key, $kept->outcome, $kept->round));

            return;
        }

        $this->escalate($found);
    }

    // With the record of its failure as its failure stamp, so an escalation parked for good ends in escalation_failed and its change is no longer pending.
    private function escalate(RecurringP1Found $found): void
    {
        $escalation = new EscalateRecurringP1($found->round, $found->finding, $found->key);

        $this->commands->dispatch($escalation, [RecordFailedEscalation::onFailureOf($escalation)]);
    }
}
