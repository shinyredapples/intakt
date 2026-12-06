<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

enum HeadAdmission: string
{
    case Pending = 'pending';
    case Red = 'red';
    case Green = 'green';
    // Kept apart from Green, because a head whose CI is still running is taken only after every head whose CI has finished.
    case AdmittedByAge = 'admitted_by_age';
    // Kept apart from Pending, because the caller must nudge the forge once and then hand the head over, which a plain wait never does.
    case MissedStart = 'missed_start';
    // Kept apart from Red, because the ledger line and the owner must tell a head that does not boot from a failed CI run.
    case FailedBoot = 'failed_boot';

    // True for both, because a missed start holds no lock or lane either until the nudge or the hand-over is done.
    public function waits(): bool
    {
        return self::Pending === $this || self::MissedStart === $this;
    }

    public function startsRound(): bool
    {
        return self::Green === $this || self::AdmittedByAge === $this;
    }

    // Lower is taken first, so finished CI goes before a head admitted by age and both before a head that still waits.
    public function rank(): int
    {
        return match ($this) {
            self::Green, self::Red, self::FailedBoot => 0,
            self::AdmittedByAge => 1,
            self::Pending, self::MissedStart => 2,
        };
    }
}
