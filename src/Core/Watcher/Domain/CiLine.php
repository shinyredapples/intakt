<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\RedCiCause;
use Intakt\Core\Watcher\Contract\HeadPendingCause;
use Intakt\Core\Watcher\Contract\NewestCi;

// One rule for what a line says of CI, because a wait for the head's commit or a head that did not boot is no CI result.
final readonly class CiLine
{
    public static function says(?RecordedEvent $line): ?NewestCi
    {
        if (!$line instanceof RecordedEvent) {
            return null;
        }

        $cause = PayloadFields::of($line)->text('cause');

        return match (true) {
            LedgerEventKind::HeadPending === $line->event->kind && HeadPendingCause::HeadNotFetched->value !== $cause => NewestCi::Pending,
            LedgerEventKind::HeadRed === $line->event->kind && (PayloadFields::of($line)->lacks('cause') || RedCiCause::CiCancelled->value === $cause) => NewestCi::Red,
            default => null,
        };
    }
}
