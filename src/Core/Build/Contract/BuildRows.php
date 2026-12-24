<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;

// What a recorded row of a build or rework stands for, told once, because the rework limit and the columns of a report must not disagree about the same row.
final readonly class BuildRows
{
    // Not a merge of main after a blocker, because nothing sent that head back.
    public static function isSendBack(RecordedEvent $row): bool
    {
        return LedgerEventKind::ReworkAccepted === $row->event->kind && null === PayloadFields::of($row)->text('blocker_merge');
    }

    // Told by the usage, because a job that ran and asked a question records what its session used, while a bug task parked for a missing part ran none.
    public static function isParkedBeforeItsJob(RecordedEvent $row): bool
    {
        $fields = PayloadFields::of($row);

        return LedgerEventKind::BuildStepEnded === $row->event->kind
            && BuildStep::BuildJob->value === $fields->text('step')
            && BuildStepOutcome::Asked->value === $fields->text('outcome')
            && $fields->lacks('usage');
    }
}
