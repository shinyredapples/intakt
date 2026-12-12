<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\EscalateRecurringP1;

use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Review\Contract\BudgetOutcome;
use Intakt\Core\Review\Contract\EscalationStillPending;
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
     *
     * @throws EscalationStillPending
     */
    public function refusalIn(array $rounds, RecordedEvents $read, string $change): ?TaskHandedOverAtReviewBudget
    {
        foreach ($read as $recorded) {
            if (LedgerEventKind::JudgeDone === $recorded->event->kind && BudgetOutcome::HandOver === $this->budgetIn($recorded, $rounds, $change)) {
                return TaskHandedOverAtReviewBudget::of($change);
            }
        }

        return null;
    }

    // Pending, never no hand-over, because the row that cannot be read may be the one that handed the head over.
    /**
     * @param array<string, true> $rounds
     *
     * @throws EscalationStillPending
     */
    private function budgetIn(RecordedEvent $recorded, array $rounds, string $change): ?BudgetOutcome
    {
        $done = $this->payloads->of($recorded, VerdictStepDone::class);

        if (!$done instanceof VerdictStepDone) {
            return $this->namesOneOf($recorded, $rounds) ? throw EscalationStillPending::of($change) : null;
        }

        return isset($rounds[$done->round]) ? $done->budget : null;
    }

    // By its round when that still reads, else by any of the rounds named in the row, because a row whose round cannot be read cannot show that it is on an older head.
    /**
     * @param array<string, true> $rounds
     */
    private function namesOneOf(RecordedEvent $recorded, array $rounds): bool
    {
        $row = json_decode($recorded->event->payload, true);
        $round = is_array($row) ? ($row['round'] ?? null) : null;

        if (is_string($round)) {
            return isset($rounds[$round]);
        }

        return array_any(array_keys($rounds), static fn (string $id): bool => str_contains($recorded->event->payload, $id));
    }
}
