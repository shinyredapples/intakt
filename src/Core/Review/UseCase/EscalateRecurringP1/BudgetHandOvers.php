<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\EscalateRecurringP1;

use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Review\Contract\BudgetOutcome;
use Intakt\Core\Review\Contract\TaskHandedOverAtReviewBudget;
use Intakt\Core\Review\Contract\VerdictStepDone;

// Read from the judge_done rows the caller already read, because the refusal and the escalation outcome must come from one settled read of the ledger.
final readonly class BudgetHandOvers
{
    public function __construct(
        private LedgerPayloads $payloads,
    ) {
    }

    // Any judged round on the latest head that the budget handed over, because a later round on that head reviews the same code; a newer head releases it, since the Maintainer or a person pushed it.
    /**
     * @param array<string, true> $rounds
     */
    public function refusalIn(array $rounds, RecordedEvents $read, string $change): ?TaskHandedOverAtReviewBudget
    {
        foreach ($read as $recorded) {
            $done = LedgerEventKind::JudgeDone === $recorded->event->kind ? $this->payloads->of($recorded, VerdictStepDone::class) : null;

            if ($done instanceof VerdictStepDone && isset($rounds[$done->round]) && BudgetOutcome::HandOver === $done->budget) {
                return TaskHandedOverAtReviewBudget::of($change);
            }
        }

        return null;
    }
}
