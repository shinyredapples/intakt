<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

enum HeadAdmission: string
{
    case Pending = 'pending';
    case Red = 'red';
    case Green = 'green';
    // Pending with no run for the missed-start time: the caller nudges the forge once, then hands the head over.
    case MissedStart = 'missed_start';
    // Kept apart from Red, because the ledger line and the owner must tell a head that does not boot from a failed CI run.
    case FailedBoot = 'failed_boot';

    // A missed start waits like a pending head until the nudge or the hand-over has been done.
    public function waits(): bool
    {
        return self::Pending === $this || self::MissedStart === $this;
    }
}
