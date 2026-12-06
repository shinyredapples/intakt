<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

enum HeadAdmission: string
{
    case Pending = 'pending';
    case Red = 'red';
    case Green = 'green';
    // Kept apart from Pending, because the caller must nudge the forge once and then hand the head over, which a plain wait never does.
    case MissedStart = 'missed_start';
    // Kept apart from Red, because the ledger line and the owner must tell a head that does not boot from a failed CI run.
    case FailedBoot = 'failed_boot';

    // True for both, because a missed start holds no lock or lane either until the nudge or the hand-over is done.
    public function waits(): bool
    {
        return self::Pending === $this || self::MissedStart === $this;
    }
}
