<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use DateTimeImmutable;

// Decided from the head's stored times alone, so two turns that read the same row decide alike: see docs/design/05-architecture/08-merge.md, "A missed CI start is detected".
enum MissedCiStart: string
{
    case Wait = 'wait';
    case ReadOnce = 'read_once';
    case HandOver = 'hand_over';
    // Ten minutes, the design's set time, because a forge starts a run within seconds of a push and a slow runner queue still shows a queued run.
    public const int AFTER_SECONDS = 600;

    // A look that found no run for the first time counts from now, because its time is not stored before the look.
    public static function of(ReviewLaneHead $head, DateTimeImmutable $now): self
    {
        if (!$head->ciNudgedAt instanceof DateTimeImmutable) {
            return self::hasPassed($head->noRunsSince ?? $now, $now) ? self::ReadOnce : self::Wait;
        }

        return self::hasPassed($head->ciNudgedAt, $now) ? self::HandOver : self::Wait;
    }

    private static function hasPassed(DateTimeImmutable $since, DateTimeImmutable $now): bool
    {
        return $now->getTimestamp() - $since->getTimestamp() >= self::AFTER_SECONDS;
    }
}
