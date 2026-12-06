<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Outage\Contract\StepResumed;
use Intakt\Core\Review\Contract\InterruptedStep;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewEventNotRecorded;

// Kept in the ledger and not on the reviewer row, because step_resumed is the row the dashboard reads and a second copy of the fact could disagree.
final readonly class ResumedInterruptions
{
    public function __construct(private Ledger $ledger)
    {
    }

    public function has(InterruptedStep $step): bool
    {
        $newest = $this->ledger->newestOfKindAbout(LedgerEventKind::StepResumed, $step->step);

        if (!$newest instanceof RecordedEvent) {
            return false;
        }

        $payload = json_decode($newest->event->payload, true, flags: JSON_THROW_ON_ERROR);

        return is_array($payload) && ($payload['interruption'] ?? null) === $step->interruption;
    }

    public function record(InterruptedStep $step): void
    {
        $resumed = new StepResumed($step->step, $step->session, $step->interruption);
        $result = $this->ledger->append(new LedgerEvent(LedgerEventKind::StepResumed, json_encode($resumed, JSON_THROW_ON_ERROR), $step->step));

        if (!$result->succeeded()) {
            throw ReviewEventNotRecorded::for(LedgerEventKind::StepResumed->value, (string) $result->failure);
        }
    }
}
