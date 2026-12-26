<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\Infrastructure;

use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;

// One reading for both sides of the task report, because only equal causes compare.
final readonly class HandOverCause
{
    private const string RECURRING_P1 = 'recurring_p1';
    private const string UNREADABLE = 'unreadable';

    public static function of(RecordedEvent $recorded): ?string
    {
        return match ($recorded->event->kind) {
            LedgerEventKind::TaskHandedOver, LedgerEventKind::ReviewCyclesHandedOver, LedgerEventKind::CiStartHandedOver => self::recordedIn($recorded),
            LedgerEventKind::HeadSplitRequested => OutcomeCause::SplitTier->value,
            LedgerEventKind::RecurringP1HandedOver => self::RECURRING_P1,
            default => null,
        };
    }

    // Only a plain name, because free text could carry a limit or a reset time into the report; still counted, so no hand-over goes missing unseen.
    private static function recordedIn(RecordedEvent $recorded): string
    {
        $cause = PayloadFields::of($recorded)->text('cause') ?? '';

        return 1 === preg_match('/^[a-z][a-z_-]{0,39}$/D', $cause) ? $cause : self::UNREADABLE;
    }
}
